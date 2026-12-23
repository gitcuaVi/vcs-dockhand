<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Freshdesk\FreshdeskApi;
use App\Services\RecordingConverter;
use App\Services\RecordingLinkSecret;
use App\Services\RecordingStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Finding A2 review DH01: chuyển file ghi âm OGG sang tên không đoán được (RecordingConverter::oggFilename).
 * 1. Đổi tên file recording-<mã cuộc gọi>.ogg -> recording-<mã cuộc gọi>-<mã kiểm tra>.ogg. Cũng dùng khi đổi RECORDING_LINK_SECRET:
 *    file có mã kiểm tra theo khoá cũ (APP_KEY hoặc RECORDING_LINK_SECRET_PREVIOUS) được đổi sang mã theo khoá mới.
 *    Xét cả thư mục làm việc và kho S3 (bản trên máy chủ bị xóa khi kho đã có file, nên phần lớn file chỉ còn trên kho).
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

    /** Cột lưu link cũ còn nằm trong Note cho tới khi Note được sửa (migration finding N8) */
    private const PENDING_COLUMN = 'recording_note_old_url';

    private bool $apply = false;

    private ?bool $pendingColumnExists = null;

    /** @var array<int, int> Liên kết đã xử lý trong lần chạy này (không thử lại Note ngay trong cùng lần) */
    private array $processedLinkIds = [];

    /** @var array<string, int> */
    private array $stats = ['files' => 0, 'renamed' => 0, 'links' => 0, 'retried' => 0, 'notes' => 0, 'notes_failed' => 0, 'unknown' => 0];

    public function handle(): int
    {
        $this->apply = (bool) $this->option('apply');
        // Mỗi lần chạy bắt đầu sạch (đối tượng lệnh có thể được dùng lại)
        $this->stats = array_fill_keys(array_keys($this->stats), 0);
        $this->processedLinkIds = [];
        $this->pendingColumnExists = null;
        try {
            RecordingLinkSecret::current();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info($this->apply ? '== CHẠY THẬT ==' : '== CHẠY THỬ (không thay đổi gì, thêm --apply để thực hiện) ==');

        try {
            $pendingFiles = $this->pendingFiles();
        } catch (Throwable $e) {
            $this->error('Không liệt kê được file trên kho ghi âm, chưa kết luận được: '.$e->getMessage());

            return self::FAILURE;
        }
        foreach ($pendingFiles as [$oldName, $newName]) {
            $this->stats['files']++;
            $this->line("File: {$oldName} -> {$newName}");
            if ($this->apply && ! $this->renameFile($oldName, $newName)) {
                continue;
            }
            $this->updateLinks($oldName, $newName);
        }
        $this->retryPendingNotes();

        $this->table(['File', 'Đã đổi tên', 'Link DB', 'Note thử lại', 'Note đã sửa', 'Note lỗi', 'Bỏ qua (mã lạ)'], [[
            $this->stats['files'], $this->stats['renamed'], $this->stats['links'], $this->stats['retried'], $this->stats['notes'], $this->stats['notes_failed'], $this->stats['unknown'],
        ]]);
        if ($this->stats['notes_failed'] > 0) {
            $this->warn('Còn Note chưa sửa được: chạy lại lệnh này để thử lại (link cũ được lưu trong cột '.self::PENDING_COLUMN.').');
        }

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
        $localNames = array_map('basename', glob((new RecordingConverter)->getStorageDir().DIRECTORY_SEPARATOR.'recording-*.ogg') ?: []);
        foreach ($localNames as $name) {
            $this->addPending($pending, $name);
        }
        $storedCount = 0;
        $isLocalName = array_flip($localNames);
        foreach (app(RecordingStorage::class)->filenames() as $name) {
            $storedCount++;
            if (! isset($isLocalName[$name])) {
                $this->addPending($pending, $name);
            }
        }
        $this->line('Đã quét: '.count($localNames)." file trên máy chủ, {$storedCount} file trên kho S3");
        $pending = array_values($pending);
        sort($pending);
        $limit = (int) $this->option('limit');

        return $limit > 0 ? array_slice($pending, 0, $limit) : $pending;
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $pending
     */
    private function addPending(array &$pending, string $name): void
    {
        if (preg_match(self::OLD_NAME, $name, $m) !== 1) {
            return;
        }
        $target = $this->targetName($name, $m[1]);
        if ($target !== null) {
            $pending[$name] = [$name, $target];
        }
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
                // Giữ nguyên thư mục trong kho: link thẳng của kho đã lưu chỉ được thay phần tên file
                $oldKey = $storage->locate($oldName) ?? $storage->key($oldName);
                $storage->disk()->move($oldKey, substr($oldKey, 0, -strlen($oldName)).$newName);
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
        foreach ($this->linksOfFile($oldName) as $row) {
            $oldUrl = (string) $row->recording_url;
            $newUrl = substr($oldUrl, 0, -strlen($oldName)).$newName;
            $hasNote = ! empty($row->freshdesk_note_id) && ! empty($row->ticket_id);
            // Note còn giữ link đổi lần trước mà chưa sửa được: giữ link cũ nhất đó, vì đó mới là link đang nằm trong Note
            $oldInNote = $this->hasPendingColumn() && ! empty($row->{self::PENDING_COLUMN}) ? (string) $row->{self::PENDING_COLUMN} : $oldUrl;
            $this->line("  Liên kết #{$row->id} (cuộc {$row->call_uniqueid}, Ticket #{$row->ticket_id})");
            if ($this->apply) {
                $update = ['recording_url' => $newUrl];
                if ($hasNote && $this->hasPendingColumn()) {
                    // Ghi trước khi sửa Note: Note lỗi thì lần chạy sau vẫn biết phải sửa (N8)
                    $update[self::PENDING_COLUMN] = $oldInNote;
                }
                DB::table('call_ticket_associations')->where('id', $row->id)->update($update);
            }
            $this->stats['links']++;
            $this->processedLinkIds[] = (int) $row->id;
            if ($hasNote) {
                $this->fixNote($row, $oldInNote, $newUrl);
            }
        }
    }

    /**
     * Liên kết trỏ tới đúng file cũ này. Dấu % và _ trong tên file là ký tự thường, không phải ký tự đại diện của LIKE (N8).
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function linksOfFile(string $oldName)
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], '/'.$oldName);

        return DB::table('call_ticket_associations')
            ->whereRaw("recording_url LIKE ? ESCAPE '!'", ['%'.$escaped])
            ->get()
            ->filter(static fn (object $row): bool => str_ends_with((string) $row->recording_url, '/'.$oldName))
            ->values();
    }

    /**
     * Thử lại các Note chưa sửa được ở lần chạy trước (độc lập với việc đổi tên file): liên kết có link cũ còn lưu trong CSDL.
     */
    private function retryPendingNotes(): void
    {
        if (! $this->hasPendingColumn()) {
            return;
        }
        $rows = DB::table('call_ticket_associations')
            ->whereNotNull(self::PENDING_COLUMN)
            ->where(self::PENDING_COLUMN, '<>', '')
            ->whereNotIn('id', $this->processedLinkIds)
            ->get();
        foreach ($rows as $row) {
            $this->line("Thử lại Note: liên kết #{$row->id} (cuộc {$row->call_uniqueid}, Ticket #{$row->ticket_id})");
            $this->stats['retried']++;
            $this->fixNote($row, (string) $row->{self::PENDING_COLUMN}, (string) $row->recording_url);
        }
    }

    /** Sửa Note của một liên kết; xong (hoặc Note không còn link cũ) thì xóa dấu "chưa sửa Note" */
    private function fixNote(object $row, string $oldUrl, string $newUrl): void
    {
        $done = $this->updateNote((int) ($row->tenant_id ?? 0), (string) $row->ticket_id, (string) $row->freshdesk_note_id, $oldUrl, $newUrl);
        if ($done && $this->apply && $this->hasPendingColumn()) {
            DB::table('call_ticket_associations')->where('id', $row->id)->update([self::PENDING_COLUMN => null]);
        }
    }

    private function hasPendingColumn(): bool
    {
        return $this->pendingColumnExists ??= Schema::hasColumn('call_ticket_associations', self::PENDING_COLUMN);
    }

    /** true = Note đã đúng (đã sửa, hoặc không còn link cũ); false = chưa sửa được, phải thử lại lần sau */
    private function updateNote(int $tenantId, string $ticketId, string $noteId, string $oldUrl, string $newUrl): bool
    {
        $api = FreshdeskApi::forTenant($tenantId);
        if ($api === null) {
            $this->warn("    Note {$noteId}: tenant {$tenantId} chưa cấu hình Freshdesk, bỏ qua");
            $this->stats['notes_failed']++;

            return false;
        }
        try {
            $note = $this->findNote($api, $ticketId, $noteId);
            if ($note === null) {
                $this->warn("    Note {$noteId}: không thấy trong Ticket #{$ticketId}");
                $this->stats['notes_failed']++;

                return false;
            }
            $body = (string) ($note['body'] ?? '');
            if (! str_contains($body, $oldUrl)) {
                $this->line("    Note {$noteId}: không chứa link cũ, bỏ qua");

                return true;
            }
            $this->line("    Note {$noteId}: ".($this->apply ? 'sửa link' : 'sẽ sửa link'));
            if ($this->apply) {
                $this->pauseForFreshdesk();
                $api->put("/api/v2/conversations/{$noteId}", ['body' => str_replace($oldUrl, $newUrl, $body)]);
            }
            $this->stats['notes']++;

            return true;
        } catch (Throwable $e) {
            $this->error("    Note {$noteId}: ".$e->getMessage());
            $this->stats['notes_failed']++;

            return false;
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
