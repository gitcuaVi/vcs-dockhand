<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use App\Services\RecordingConverter;
use App\Services\RecordingStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding A2 (review DH01 vòng 3): file ghi âm nằm ngoài public/, link hết hạn theo thời hạn lưu file.
 * - Thư mục làm việc ngoài public; /uploads/recordings/<tên> do backend trả (file chưa lên kho) hoặc chuyển sang kho.
 * - Kho S3 đã có file thì xóa bản trên máy chủ ngay khi dùng xong.
 * - Quá thời hạn lưu thì không tạo lại file từ WAV.
 * - cti:recordings-secure-links xét cả file nằm trên kho.
 */
final class ReviewDh01PrivateRecordingsTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const APP_URL = 'https://cti.example.test';

    private const DOMAIN = 'demo.freshdesk.com';

    private string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workDir = sys_get_temp_dir().'/a2r3_'.uniqid();
        mkdir($this->workDir, 0777, true);
        config(['filesystems.disks.recordings.work_dir' => $this->workDir, 'app.url' => self::APP_URL]);

        $this->createMitekTables();
        $this->createLoginTables();
        if (! Schema::hasColumn('groups', 'config')) {
            Schema::table('groups', fn (Blueprint $t) => $t->text('config')->nullable());
        }
        $this->seedTenantAndAgent('cti_admin');
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => self::DOMAIN, 'api_key' => 'k'])]);
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->string('call_uniqueid', 64)->unique();
            foreach (['ticket_id', 'customer_phone', 'status', 'recording_url', 'freshdesk_note_id', 'recording_note_old_url'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        config(['database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            foreach (['uniqueid', 'linkedid', 'src', 'dst', 'cnum', 'channel', 'dstchannel', 'recordingfile', 'disposition', 'lastapp', 'dcontext'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('calldate')->nullable();
            $t->integer('billsec')->default(0);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->workDir);
        parent::tearDown();
    }

    private function useRemoteDisk(bool $publicLink = false): void
    {
        config(['filesystems.disks.recordings.driver' => 'fake-remote', 'filesystems.disks.recordings.public_link' => $publicLink]);
        Storage::fake(RecordingStorage::DISK);
    }

    private function useBrokenRemoteDisk(): void
    {
        config(['filesystems.disks.recordings.driver' => 'fake-remote']);
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andThrow(new RuntimeException('Kho dừng'));
        Storage::set(RecordingStorage::DISK, $disk);
    }

    private function store(): Filesystem
    {
        return Storage::disk(RecordingStorage::DISK);
    }

    private function oggName(string $callId): string
    {
        return (new RecordingConverter)->oggFilename($callId);
    }

    private function storeKey(string $callId): string
    {
        return app(RecordingStorage::class)->key($this->oggName($callId));
    }

    /** File OGG thật 1 giây (sox có trong image chạy test) */
    private function realOgg(): string
    {
        $path = $this->workDir.'/mau.ogg';
        exec(sprintf('sox -n -r 8000 -c 1 %s synth 1 sine 440 2>&1', escapeshellarg($path)));
        $content = (string) file_get_contents($path);
        unlink($path);

        return $content;
    }

    private function seedCall(string $callId): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            'uniqueid' => $callId, 'linkedid' => $callId, 'src' => '0901234567', 'dst' => '5000', 'dstchannel' => 'PJSIP/2000-0002',
            'recordingfile' => 'q-5000-0901234567-'.$callId.'.wav', 'calldate' => date('Y-m-d H:i:s', (int) $callId), 'disposition' => 'ANSWERED', 'billsec' => 1,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $identity = ['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_admin'];

        return ['Authorization' => 'Bearer '.CtiAuthConfig::tokenService()->issueAccess($identity)['access_token']];
    }

    private function recentCallId(int $daysAgo = 0): string
    {
        return (time() - $daysAgo * 86400).'.7';
    }

    // ---------- Thư mục ngoài public ----------

    #[Test]
    public function recordings_are_kept_outside_the_public_folder(): void
    {
        $default = (require config_path('filesystems.php'))['disks']['recordings'];

        $this->assertSame(storage_path('app/private/recordings'), $default['work_dir']);
        $this->assertSame($default['work_dir'], $default['root'], 'Kho local dùng chung thư mục làm việc');
        $this->assertStringStartsNotWith(public_path(), $default['work_dir']);
        $this->assertSame($this->workDir, (new RecordingConverter)->getStorageDir());
    }

    #[Test]
    public function local_file_is_served_by_the_backend_with_range_support(): void
    {
        $name = $this->oggName($this->recentCallId());
        file_put_contents($this->workDir.'/'.$name, 'OggS-0123456789');

        $response = $this->get('/uploads/recordings/'.$name, ['Range' => 'bytes=0-3']);

        $response->assertStatus(206)->assertHeader('Content-Type', 'audio/ogg')->assertHeader('Content-Range', 'bytes 0-3/15');
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'), 'Proxy / CDN không được giữ bản sao');
        $this->assertStringNotContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    #[Test]
    public function guessable_old_name_is_refused_even_when_the_file_exists(): void
    {
        file_put_contents($this->workDir.'/recording-1795000003_1.ogg', 'OggS');

        $this->get('/uploads/recordings/recording-1795000003_1.ogg')->assertNotFound();
    }

    #[Test]
    public function framework_storage_route_does_not_expose_recordings_without_signature(): void
    {
        $this->get('/storage/recordings/'.$this->oggName($this->recentCallId()))->assertForbidden();
    }

    // ---------- Link app khi dùng kho S3 ----------

    #[Test]
    public function file_not_yet_in_the_store_is_served_by_the_backend(): void
    {
        $this->useRemoteDisk();
        $name = $this->oggName($this->recentCallId());
        file_put_contents($this->workDir.'/'.$name, 'OggS');

        $this->get('/uploads/recordings/'.$name)->assertOk();
        $this->get('/uploads/recordings/'.$this->oggName('1795000009.9'))->assertNotFound();
    }

    #[Test]
    public function store_failure_falls_back_to_the_local_file_or_reports_503(): void
    {
        $this->useBrokenRemoteDisk();
        $name = $this->oggName($this->recentCallId());
        file_put_contents($this->workDir.'/'.$name, 'OggS');

        $this->get('/uploads/recordings/'.$name)->assertOk();
        $this->get('/uploads/recordings/'.$this->oggName('1795000009.9'))->assertStatus(503);
    }

    #[Test]
    public function app_link_redirects_to_the_direct_link_when_public_link_is_enabled(): void
    {
        $this->useRemoteDisk(publicLink: true);
        $callId = $this->recentCallId();
        $this->store()->put($this->storeKey($callId), 'OggS');

        $this->get('/uploads/recordings/'.$this->oggName($callId))->assertRedirect($this->store()->url($this->storeKey($callId)));
    }

    // ---------- API tải về ----------

    #[Test]
    public function download_api_reads_the_private_folder_and_pulls_from_the_store_when_missing(): void
    {
        $local = $this->recentCallId();
        $remote = (time() - 60).'.8';
        foreach ([$local, $remote] as $callId) {
            $this->seedCall($callId);
        }
        $url = fn (string $callId): string => '/api/v1/calls/download-recording?url='.urlencode(self::APP_URL.'/uploads/recordings/'.$this->oggName($callId));
        file_put_contents($this->workDir.'/'.$this->oggName($local), 'OggS-local');
        $this->assertSame('OggS-local', $this->get($url($local), $this->headers())->assertOk()->getContent());

        $this->useRemoteDisk();
        $this->store()->put($this->storeKey($remote), 'OggS-kho');
        $this->assertSame('OggS-kho', $this->get($url($remote), $this->headers())->assertOk()->getContent());
    }

    // ---------- Xóa bản trên máy chủ khi kho đã có ----------

    #[Test]
    public function local_copy_is_removed_right_after_use_once_the_store_has_the_file(): void
    {
        $this->useRemoteDisk(publicLink: true);
        $callId = $this->recentCallId();
        $this->seedCall($callId);
        $this->store()->put($this->storeKey($callId), $this->realOgg());

        $this->getJson("/api/v1/calls/{$callId}/recording", $this->headers())->assertOk()
            ->assertJsonPath('data.recording_url', $this->store()->url($this->storeKey($callId)))
            ->assertJsonPath('data.recording_duration_seconds', 1);

        $this->assertSame([], glob($this->workDir.'/*'), 'Dùng xong thì máy chủ không còn bản nào');
        $this->store()->assertExists($this->storeKey($callId));
    }

    #[Test]
    public function second_playback_answers_from_the_store_without_pulling_the_file(): void
    {
        $this->useRemoteDisk(publicLink: true);
        $callId = $this->recentCallId();
        $this->seedCall($callId);
        $ogg = $this->realOgg();
        $this->store()->put($this->storeKey($callId), $ogg);
        $first = $this->getJson("/api/v1/calls/{$callId}/recording", $this->headers())->assertOk()->json('data');

        // Cùng kích thước nhưng không còn là OGG hợp lệ: nếu còn kéo về và kiểm tra lại thì lần này sẽ lỗi
        $this->store()->put($this->storeKey($callId), str_repeat('x', strlen($ogg)));

        $this->assertSame($first, $this->getJson("/api/v1/calls/{$callId}/recording", $this->headers())->assertOk()->json('data'));
    }

    #[Test]
    public function local_copy_is_kept_when_the_store_does_not_have_the_same_file(): void
    {
        $this->useRemoteDisk();
        $storage = app(RecordingStorage::class);
        $missing = $this->oggName($this->recentCallId());
        $partial = $this->oggName((time() - 60).'.8');
        foreach ([$missing, $partial] as $name) {
            file_put_contents($this->workDir.'/'.$name, 'OggS-day-du');
        }
        $this->store()->put($storage->key($partial), 'OggS');

        $this->assertFalse($storage->discardLocalCopy($missing, $this->workDir.'/'.$missing));
        $this->assertFalse($storage->discardLocalCopy($partial, $this->workDir.'/'.$partial));
        $this->useBrokenRemoteDisk();
        $this->assertFalse($storage->discardLocalCopy($missing, $this->workDir.'/'.$missing));

        $this->assertCount(2, glob($this->workDir.'/*'));
    }

    #[Test]
    public function local_copy_is_kept_when_keep_days_is_set_or_the_store_is_local(): void
    {
        $callId = $this->recentCallId();
        $path = $this->workDir.'/'.$this->oggName($callId);
        $this->seedCall($callId);
        file_put_contents($path, $this->realOgg());
        $this->getJson("/api/v1/calls/{$callId}/recording", $this->headers())->assertOk();
        $this->assertFileExists($path, 'Kho local: đây là bản duy nhất');

        $this->useRemoteDisk();
        config(['filesystems.disks.recordings.local_keep_days' => 1]);
        $this->store()->put($this->storeKey($callId), (string) file_get_contents($path));
        unlink($path);
        Cache::flush(); // quên thời lượng đã ghi để lần này phải kéo file về
        $this->getJson("/api/v1/calls/{$callId}/recording", $this->headers())->assertOk();
        $this->assertFileExists($path);
    }

    #[Test]
    public function sync_removes_leftover_copies_but_not_a_file_that_was_just_created(): void
    {
        $this->useRemoteDisk();
        $leftover = $this->oggName($this->recentCallId());
        $fresh = $this->oggName((time() - 60).'.8');
        foreach ([$leftover, $fresh] as $name) {
            file_put_contents($this->workDir.'/'.$name, 'OggS');
            $this->store()->put(app(RecordingStorage::class)->key($name), 'OggS');
        }
        touch($this->workDir.'/'.$leftover, time() - 3600);

        $this->artisan('cti:recordings-sync')->assertSuccessful();

        $this->assertSame([$fresh], array_map('basename', glob($this->workDir.'/*')), 'File vừa tạo có thể đang được dùng');
    }

    // ---------- Hết hạn theo thời hạn lưu ----------

    #[Test]
    public function expired_recording_is_not_created_again_from_the_pbx_file(): void
    {
        $this->useRemoteDisk(publicLink: true);
        config(['filesystems.disks.recordings.retention_days' => 180, 'app.recording_url' => 'http://127.0.0.1:9']);
        $callId = $this->recentCallId(181);
        $this->seedCall($callId);

        foreach (['/recording', '/recording/download'] as $suffix) {
            $this->getJson("/api/v1/calls/{$callId}{$suffix}", $this->headers())
                ->assertStatus(410)
                ->assertJsonPath('message', 'Ghi âm của cuộc gọi này đã hết hạn lưu.');
        }
        $this->assertSame([], $this->store()->allFiles());
    }

    #[Test]
    public function expired_recording_still_plays_while_the_store_keeps_the_file(): void
    {
        $this->useRemoteDisk(publicLink: true);
        config(['filesystems.disks.recordings.retention_days' => 180]);
        $callId = $this->recentCallId(181);
        $this->seedCall($callId);
        $this->store()->put($this->storeKey($callId), $this->realOgg());

        $this->getJson("/api/v1/calls/{$callId}/recording", $this->headers())->assertOk();
    }

    #[Test]
    public function retention_is_off_by_default_and_ignores_calls_without_a_timestamp(): void
    {
        $storage = app(RecordingStorage::class);
        $this->assertFalse($storage->isExpired($this->oggName($this->recentCallId(3650))));

        config(['filesystems.disks.recordings.retention_days' => 180]);
        $this->assertTrue($storage->isExpired($this->oggName($this->recentCallId(181))));
        $this->assertFalse($storage->isExpired($this->oggName($this->recentCallId(179))));
        $this->assertFalse($storage->isExpired($this->oggName('call-abc')));
    }

    #[Test]
    public function sync_does_not_push_an_expired_file_back_to_the_store(): void
    {
        $this->useRemoteDisk();
        config(['filesystems.disks.recordings.retention_days' => 180]);
        $expired = $this->oggName($this->recentCallId(181));
        file_put_contents($this->workDir.'/'.$expired, 'OggS');

        $this->artisan('cti:recordings-sync')->assertSuccessful();

        $this->assertSame([], $this->store()->allFiles());
        $this->assertFileDoesNotExist($this->workDir.'/'.$expired);
    }

    // ---------- cti:recordings-secure-links xét cả kho ----------

    private function seedOldFileInStore(string $publicBase): string
    {
        $this->store()->put('2026/11/18/recording-1795000003_1.ogg', 'OggS');
        $oldUrl = $publicBase.'/2026/11/18/recording-1795000003_1.ogg';
        DB::table('call_ticket_associations')->insert([
            'call_uniqueid' => '1795000003.1', 'ticket_id' => '500', 'customer_phone' => '0909', 'status' => 'assigned',
            'recording_url' => $oldUrl, 'freshdesk_note_id' => '77',
        ]);
        Http::fake([
            self::DOMAIN.'/api/v2/tickets/500/conversations*' => Http::response([['id' => 77, 'body' => "<a href=\"{$oldUrl}\">Nghe</a>"]]),
            self::DOMAIN.'/api/v2/conversations/77' => Http::response(['id' => 77]),
        ]);

        return $oldUrl;
    }

    #[Test]
    public function secure_links_renames_old_files_that_exist_only_in_the_store_and_fixes_direct_links(): void
    {
        $this->useRemoteDisk(publicLink: true);
        $base = 'https://s3.example.test/vcs-callcenter/recordings';
        $this->seedOldFileInStore($base);
        $newUrl = $base.'/2026/11/18/'.$this->oggName('1795000003.1');

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])
            ->expectsOutputToContain('Đã quét: 0 file trên máy chủ, 1 file trên kho S3')
            ->assertSuccessful();

        $this->assertSame(['2026/11/18/'.$this->oggName('1795000003.1')], $this->store()->allFiles());
        $this->assertSame($newUrl, DB::table('call_ticket_associations')->value('recording_url'));
        Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'PUT' && str_contains((string) $r['body'], $newUrl));
    }

    #[Test]
    public function secure_links_dry_run_reports_store_files_without_changing_them(): void
    {
        $this->useRemoteDisk(publicLink: true);
        $oldUrl = $this->seedOldFileInStore('https://s3.example.test/b/recordings');

        $this->artisan('cti:recordings-secure-links')
            ->expectsOutputToContain('recording-1795000003_1.ogg -> '.$this->oggName('1795000003.1'))
            ->assertSuccessful();

        $this->assertSame(['2026/11/18/recording-1795000003_1.ogg'], $this->store()->allFiles());
        $this->assertSame($oldUrl, DB::table('call_ticket_associations')->value('recording_url'));
    }

    #[Test]
    public function secure_links_fails_instead_of_reporting_zero_when_the_store_cannot_be_listed(): void
    {
        $this->useBrokenRemoteDisk();

        $this->artisan('cti:recordings-secure-links')->assertFailed();
    }

    #[Test]
    public function file_present_on_both_sides_is_processed_once(): void
    {
        $this->useRemoteDisk();
        $this->seedOldFileInStore('https://s3.example.test/b/recordings');
        file_put_contents($this->workDir.'/recording-1795000003_1.ogg', 'OggS');

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        $this->assertSame([$this->oggName('1795000003.1')], array_map('basename', glob($this->workDir.'/*')));
        $this->assertCount(1, $this->store()->allFiles());
        Cache::flush();
        $this->artisan('cti:recordings-secure-links')->expectsOutputToContain('Đã quét: 1 file trên máy chủ, 1 file trên kho S3')->assertSuccessful();
    }
}
