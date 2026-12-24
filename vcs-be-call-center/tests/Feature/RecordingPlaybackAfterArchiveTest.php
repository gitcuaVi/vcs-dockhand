<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\Managers\CallTicketController;
use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\RecordingConverter;
use App\Services\RecordingStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * File WAV gốc bị tổng đài xóa sau N ngày: Lịch sử, Báo cáo, tải về và Private Note phải dùng chung file mà lệnh
 * cti:recordings-archive đã đẩy lên kho, dù mỗi chỗ gọi bằng một mã khác nhau của cùng cuộc gọi.
 */
final class RecordingPlaybackAfterArchiveTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    /** Không có gì lắng nghe ở đây: file WAV trên tổng đài đã bị xóa */
    private const PBX = 'http://127.0.0.1:9';

    private string $workDir;

    private string $linkedId;

    private string $legId;

    /** Mã nằm trong tên file ghi âm */
    private string $recordingId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir().'/sau_luu_'.uniqid();
        mkdir($this->workDir, 0777, true);
        config([
            'app.recording_url' => self::PBX,
            'filesystems.disks.recordings.work_dir' => $this->workDir,
            'filesystems.disks.recordings.driver' => 'fake-remote',
            'filesystems.disks.recordings.public_link' => true,
            'database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        Storage::fake(RecordingStorage::DISK);
        $this->createMitekTables();
        $this->createLoginTables();
        if (! Schema::hasColumn('groups', 'config')) {
            Schema::table('groups', fn (Blueprint $t) => $t->text('config')->nullable());
        }
        $this->seedTenantAndAgent('cti_admin');
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => '127.0.0.1:9', 'api_key' => 'k'])]);
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            foreach (['call_uniqueid', 'ticket_id', 'customer_phone', 'status', 'recording_url', 'freshdesk_note_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            foreach (['uniqueid', 'linkedid', 'src', 'dst', 'cnum', 'channel', 'dstchannel', 'recordingfile', 'disposition', 'lastapp', 'dcontext'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('calldate')->nullable();
            $t->integer('billsec')->default(0);
        });
        $this->seedCall();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->workDir);
        parent::tearDown();
    }

    /** Cuộc gọi vào qua hàng đợi: mã chung, mã chặng Agent và mã trong tên file ghi âm đều khác nhau */
    private function seedCall(): void
    {
        $start = time() - 3600;
        [$this->linkedId, $this->recordingId, $this->legId] = ["{$start}.7", ($start + 1).'.8', ($start + 2).'.9'];
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            'uniqueid' => $this->legId, 'linkedid' => $this->linkedId, 'src' => '0901234567', 'dst' => '5000', 'dstchannel' => 'PJSIP/2000-0002',
            'recordingfile' => date('Ymd-His-', $start + 1).$this->recordingId.'-q-5000-0901234567.wav',
            'calldate' => date('Y-m-d H:i:s', $start), 'disposition' => 'ANSWERED', 'billsec' => 1,
        ]);
    }

    private function store(): Filesystem
    {
        return Storage::disk(RecordingStorage::DISK);
    }

    private function key(): string
    {
        return app(RecordingStorage::class)->key((new RecordingConverter)->oggFilename($this->recordingId));
    }

    private function putOgg(int $seconds): string
    {
        $path = "{$this->workDir}/mau.ogg";
        exec(sprintf('sox -n -r 8000 -c 1 %s synth %d sine 440 2>&1', escapeshellarg($path), $seconds));
        $this->store()->put($this->key(), (string) file_get_contents($path));
        unlink($path);

        return $this->store()->url($this->key());
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        $identity = ['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_admin'];

        return ['Authorization' => 'Bearer '.CtiAuthConfig::tokenService()->issueAccess($identity)['access_token']];
    }

    #[Test]
    public function playback_and_download_find_the_archived_file_by_any_id_of_the_call(): void
    {
        $url = $this->putOgg(1);

        foreach ([$this->linkedId, $this->legId] as $id) {
            $this->getJson("/api/v1/calls/{$id}/recording", $this->headers())->assertOk()->assertJsonPath('data.recording_url', $url);
            $this->get("/api/v1/calls/{$id}/recording/download", $this->headers())->assertOk();
        }
        $this->assertCount(1, $this->store()->allFiles(), 'Mỗi cuộc gọi một file trên kho');
    }

    #[Test]
    public function private_note_links_to_the_archived_file(): void
    {
        $url = $this->putOgg(1);
        DB::table('call_ticket_associations')->insert(['call_uniqueid' => $this->linkedId, 'ticket_id' => '500', 'customer_phone' => '0901234567', 'status' => 'assigned']);

        $addNote = new ReflectionMethod(CallTicketController::class, 'addRecordingNoteToTicket');
        $addNote->invoke(app(CallTicketController::class), '500', $this->linkedId, Request::create('/', 'POST'), null, 1);

        $this->assertSame($url, DB::table('call_ticket_associations')->value('recording_url'));
    }

    #[Test]
    public function duration_is_read_again_after_the_archive_replaced_the_file_with_a_longer_one(): void
    {
        $this->putOgg(1);
        $this->getJson("/api/v1/calls/{$this->linkedId}/recording", $this->headers())->assertJsonPath('data.recording_duration_seconds', 1);

        $this->putOgg(3);

        $this->getJson("/api/v1/calls/{$this->linkedId}/recording", $this->headers())->assertJsonPath('data.recording_duration_seconds', 3);
    }

    #[Test]
    public function recording_of_a_call_that_passes_midnight_is_read_from_the_folder_of_the_day_it_started(): void
    {
        $leg = (object) ['recordingfile' => '20261224-235950-1795000001.11-in-2999-0901234567.wav', 'calldate' => '2026-12-25 00:00:10'];

        $this->assertSame(self::PBX.'/2026/12/24/'.$leg->recordingfile, app(CallTicketController::class)->buildWavUrlFromCdr($leg));
    }

    #[Test]
    public function log_of_a_failed_download_hides_the_customer_phone_number(): void
    {
        Log::spy();

        $this->assertFalse((new RecordingConverter)->downloadRecording(self::PBX.'/2026/12/24/20261224-101500-1795000001.11-in-2999-0901234567.wav', "{$this->workDir}/a.wav"));

        Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn (string $message): bool => str_contains($message, '1795000001.11') && ! str_contains($message, '0901234567'));
    }
}
