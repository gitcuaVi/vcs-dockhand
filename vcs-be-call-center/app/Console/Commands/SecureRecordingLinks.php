<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Freshdesk\FreshdeskApi;
use App\Services\RecordingConverter;
use App\Services\RecordingLinkSecret;
use App\Services\RecordingStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Finding A2 review DH01: chuyển file ghi âm OGG sang tên không đoán được (RecordingConverter::oggFilename).
 * 1. Đổi tên file recording-<mã cuộc gọi>.ogg -> recording-<mã cuộc gọi>-<mã kiểm tra>.ogg. Cũng dùng khi đổi RECORDING_LINK_SECRET:
 *    file có mã kiểm tra theo khoá cũ (APP_KEY hoặc RECORDING_LINK_SECRET_PREVIOUS) được đổi sang mã theo khoá mới.
 * 2. Sửa call_ticket_associations.recording_url sang link mới.
 * 3. Sửa link trong Private Note Freshdesk (freshdesk_note_id) qua API.
 * Mặc định chỉ in ra việc sẽ làm; thêm --apply mới thay đổi. Chạy lại an toàn: phần đã chuyển thì bỏ qua.
 */
final class SecureRecordingLinks extends Command
{
    protected $signature = 'cti:recordings-secure-links
        {--apply : Thực hiện thay đổi (không có thì chỉ chạy thử)}
        {--limit=0 : Chỉ xử lý N file đầu tiên (0 = tất cả), dùng để thử trước}';

    protected $description = 'Đổi tên file ghi âm sang link không đoán được và sửa link trong DB / Private Note Freshdesk (finding A2)';

    private const OLD_NAME = '/^recording-([A-Za-z0-9_\-]+)\.ogg$/';

    private const NOTE_PAGE_SIZE = 100;

    private const MAX_NOTE_PAGES = 10;

    /** Nghỉ giữa các lệnh Freshdesk để không chiếm hạn mức của Agent (50 lệnh/phút cả tài khoản) */
    private const FRESHDESK_PAUSE_MS = 1300;

    private bool $apply = false;

    /** @var array<string, int> */
    private array $stats = ['files' => 0, 'renamed' => 0, 'links' => 0, 'notes' => 0, 'notes_failed' => 0, 'unknown' => 0];

    public function handle(): int
    {
        $this->apply = (bool) $this->option('apply');
        try {
            RecordingLinkSecret::current();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info($this->apply ? '== CHẠY THẬT ==' : '== CHẠY THỬ (không thay đổi gì, thêm --apply để thực hiện) ==');

        foreach ($this->pendingFiles() as [$oldName, $newName]) {
            $this->stats['files']++;
            $this->line("File: {$oldName} -> {$newName}");
            if ($this->apply && ! $this->renameFile($oldName, $newName)) {
                continue;
            }
            $this->updateLinks($oldName, $newName);
        }

        $this->table(['File', 'Đã đổi tên', 'Link DB', 'Note đã sửa', 'Note lỗi', 'Bỏ qua (mã lạ)'], [[
            $this->stats['files'], $this->stats['renamed'], $this->stats['links'], $this->stats['notes'], $this->stats['notes_failed'], $this->stats['unknown'],
        ]]);

        return $this->stats['notes_failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * File tên cũ chưa chuyển (bỏ qua file đã có mã kiểm tra đúng)
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function pendingFiles(): array
    {
        $pending = [];
        foreach (glob((new RecordingConverter)->getStorageDir().DIRECTORY_SEPARATOR.'recording-*.ogg') ?: [] as $path) {
            $name = basename($path);
            if (preg_match(self::OLD_NAME, $name, $m) !== 1) {
                continue;
            }
            $target = $this->targetName($name, $m[1]);
            if ($target !== null) {
                $pending[] = [$name, $target];
            }
        }
        sort($pending);
        $limit = (int) $this->option('limit');

        return $limit > 0 ? array_slice($pending, 0, $limit) : $pending;
    }

    /**
     * Tên mới của file, hoặc null nếu không cần đổi:
     * - Chưa có mã kiểm tra (tên cũ): gắn mã theo khoá hiện tại.
     * - Mã đúng theo khoá hiện tại: bỏ qua.
     * - Mã đúng theo khoá cũ (APP_KEY hoặc RECORDING_LINK_SECRET_PREVIOUS): thay bằng mã theo khoá hiện tại.
     * - Mã không khớp khoá nào: không đoán, bỏ qua và báo (tránh nối thêm mã thứ hai vào tên file).
     */
    private function targetName(string $name, string $safeId): ?string
    {
        $callId = $this->stripTag($safeId);
        if ($callId === null) {
            return RecordingConverter::oggFilenameForSafeId($safeId);
        }
        if (RecordingConverter::oggFilenameForSafeId($callId) === $name) {
            return null;
        }
        foreach (RecordingLinkSecret::previous() as $oldSecret) {
            if (RecordingConverter::oggFilenameForSafeId($callId, $oldSecret) === $name) {
                return RecordingConverter::oggFilenameForSafeId($callId);
            }
        }
        $this->warn("Bỏ qua {$name}: mã kiểm tra không khớp khoá hiện tại hay khoá cũ nào");
        $this->stats['unknown']++;

        return null;
    }

    /** "<mã>-<mã kiểm tra>" -> "<mã>"; không có đuôi mã kiểm tra thì null */
    private function stripTag(string $id): ?string
    {
        $pattern = '/^(.+)-[0-9a-f]{'.RecordingConverter::LINK_TAG_LENGTH.'}$/';

        return preg_match($pattern, $id, $m) === 1 ? $m[1] : null;
    }

    private function renameFile(string $oldName, string $newName): bool
    {
        $dir = (new RecordingConverter)->getStorageDir();
        $storage = app(RecordingStorage::class);
        if (is_file($dir.DIRECTORY_SEPARATOR.$newName)) {
            $this->error("  Bỏ qua {$oldName}: đã có file {$newName}");

            return false;
        }
        try {
            if (! $storage->isLocal()) {
                $storage->disk()->move($oldName, $newName);
            }
            if (is_file($dir.DIRECTORY_SEPARATOR.$oldName) && ! rename($dir.DIRECTORY_SEPARATOR.$oldName, $dir.DIRECTORY_SEPARATOR.$newName)) {
                $this->error("  Không đổi tên được {$oldName}");

                return false;
            }
        } catch (Throwable $e) {
            $this->error("  Không đổi tên được {$oldName}: ".$e->getMessage());

            return false;
        }
        $this->stats['renamed']++;

        return true;
    }

    /** Sửa recording_url và Private Note của các liên kết đang trỏ tới file cũ (mọi tenant: lệnh quản trị) */
    private function updateLinks(string $oldName, string $newName): void
    {
        $rows = DB::table('call_ticket_associations')->where('recording_url', 'like', '%/'.$oldName)->get();
        foreach ($rows as $row) {
            $oldUrl = (string) $row->recording_url;
            $newUrl = substr($oldUrl, 0, -strlen($oldName)).$newName;
            $this->line("  Liên kết #{$row->id} (cuộc {$row->call_uniqueid}, Ticket #{$row->ticket_id})");
            if ($this->apply) {
                DB::table('call_ticket_associations')->where('id', $row->id)->update(['recording_url' => $newUrl]);
            }
            $this->stats['links']++;
            if (! empty($row->freshdesk_note_id) && ! empty($row->ticket_id)) {
                $this->updateNote((int) ($row->tenant_id ?? 0), (string) $row->ticket_id, (string) $row->freshdesk_note_id, $oldUrl, $newUrl);
            }
        }
    }

    private function updateNote(int $tenantId, string $ticketId, string $noteId, string $oldUrl, string $newUrl): void
    {
        $api = FreshdeskApi::forTenant($tenantId);
        if ($api === null) {
            $this->warn("    Note {$noteId}: tenant {$tenantId} chưa cấu hình Freshdesk, bỏ qua");
            $this->stats['notes_failed']++;

            return;
        }
        try {
            $note = $this->findNote($api, $ticketId, $noteId);
            if ($note === null) {
                $this->warn("    Note {$noteId}: không thấy trong Ticket #{$ticketId}");
                $this->stats['notes_failed']++;

                return;
            }
            $body = (string) ($note['body'] ?? '');
            if (! str_contains($body, $oldUrl)) {
                $this->line("    Note {$noteId}: không chứa link cũ, bỏ qua");

                return;
            }
            $this->line("    Note {$noteId}: ".($this->apply ? 'sửa link' : 'sẽ sửa link'));
            if ($this->apply) {
                $this->pauseForFreshdesk();
                $api->put("/api/v2/conversations/{$noteId}", ['body' => str_replace($oldUrl, $newUrl, $body)]);
            }
            $this->stats['notes']++;
        } catch (Throwable $e) {
            $this->error("    Note {$noteId}: ".$e->getMessage());
            $this->stats['notes_failed']++;
        }
    }

    private function pauseForFreshdesk(): void
    {
        if (! app()->runningUnitTests()) {
            usleep(self::FRESHDESK_PAUSE_MS * 1000);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findNote(FreshdeskApi $api, string $ticketId, string $noteId): ?array
    {
        for ($page = 1; $page <= self::MAX_NOTE_PAGES; $page++) {
            $this->pauseForFreshdesk();
            $items = $api->get("/api/v2/tickets/{$ticketId}/conversations", ['per_page' => self::NOTE_PAGE_SIZE, 'page' => $page])->json();
            if (! is_array($items)) {
                return null;
            }
            foreach ($items as $item) {
                if ((string) ($item['id'] ?? '') === $noteId) {
                    return $item;
                }
            }
            if (count($items) < self::NOTE_PAGE_SIZE) {
                return null;
            }
        }

        return null;
    }
}
