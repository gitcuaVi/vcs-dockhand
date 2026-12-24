<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RecordingConverter;
use App\Services\RecordingStorage;
use Aws\S3\Exception\S3Exception;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RecordingStorageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/rec_'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function useRemoteDisk(): void
    {
        // Giả lập kho ngoài (S3) bằng một disk khác thư mục làm việc
        config(['filesystems.disks.recordings.driver' => 'fake-remote']);
        Storage::fake(RecordingStorage::DISK);
    }

    #[Test]
    public function local_disk_is_default_and_publish_pull_do_nothing(): void
    {
        $storage = app(RecordingStorage::class);
        $this->assertTrue($storage->isLocal());
        $this->assertSame(storage_path('app/private/recordings'), config('filesystems.disks.recordings.root'));

        $storage->publish($this->dir.'/khong-co.ogg', 'recording-1.ogg');
        $this->assertFalse($storage->pullIfMissing('recording-1.ogg', $this->dir.'/recording-1.ogg'));
    }

    #[Test]
    public function remote_disk_receives_published_file_and_missing_file_is_pulled_back(): void
    {
        $this->useRemoteDisk();
        $storage = app(RecordingStorage::class);
        file_put_contents($this->dir.'/recording-9.ogg', 'OggS-noi-dung');

        $storage->publish($this->dir.'/recording-9.ogg', 'recording-9.ogg');
        Storage::disk(RecordingStorage::DISK)->assertExists('recording-9.ogg');

        unlink($this->dir.'/recording-9.ogg');
        $this->assertTrue($storage->pullIfMissing('recording-9.ogg', $this->dir.'/recording-9.ogg'));
        $this->assertSame('OggS-noi-dung', file_get_contents($this->dir.'/recording-9.ogg'));
        $this->assertFalse($storage->pullIfMissing('recording-khong-co.ogg', $this->dir.'/recording-khong-co.ogg'));
    }

    #[Test]
    public function playback_link_returns_404_on_local_disk_and_rejects_bad_names(): void
    {
        $this->get('/uploads/recordings/recording-1.ogg')->assertNotFound();
        $this->get('/uploads/recordings/..%2F.env')->assertNotFound();
    }

    #[Test]
    public function playback_link_redirects_to_temporary_url_on_remote_disk(): void
    {
        $this->useRemoteDisk();
        Storage::disk(RecordingStorage::DISK)->put('recording-7-ab12ab12ab12ab12ab12.ogg', 'OggS');

        $this->get('/uploads/recordings/recording-7-ab12ab12ab12ab12ab12.ogg')->assertRedirect();
        $this->get('/uploads/recordings/recording-8-ab12ab12ab12ab12ab12.ogg')->assertNotFound();
    }

    #[Test]
    public function key_is_grouped_by_call_date_in_vietnam_time(): void
    {
        $storage = app(RecordingStorage::class);

        $this->assertSame('2026/12/11/recording-1796996656_9-ab12ab12ab12ab12ab12.ogg', $storage->key('recording-1796996656_9-ab12ab12ab12ab12ab12.ogg'));
        // 17:30 UTC ngày 11 = 00:30 ngày 12 giờ Việt Nam
        $this->assertSame('2026/12/12/recording-1797009856_1-ab12ab12ab12ab12ab12.ogg', $storage->key('recording-1797009856_1-ab12ab12ab12ab12ab12.ogg'));
    }

    #[Test]
    public function key_stays_at_root_when_call_id_has_no_timestamp(): void
    {
        $this->assertSame('recording-call_abc.ogg', app(RecordingStorage::class)->key('recording-call_abc.ogg'));
    }

    #[Test]
    public function file_is_published_into_date_folder_then_pulled_and_played_back(): void
    {
        $this->useRemoteDisk();
        $storage = app(RecordingStorage::class);
        $name = 'recording-1796996656_9-ab12ab12ab12ab12ab12.ogg';
        file_put_contents($this->dir.'/'.$name, 'OggS-moi');

        $storage->publish($this->dir.'/'.$name, $name);

        Storage::disk(RecordingStorage::DISK)->assertExists('2026/12/11/'.$name);
        Storage::disk(RecordingStorage::DISK)->assertMissing($name);
        $location = (string) $this->get('/uploads/recordings/'.$name)->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('2026/12/11/'.$name, $location);
        unlink($this->dir.'/'.$name);
        $this->assertTrue($storage->pullIfMissing($name, $this->dir.'/'.$name));
        $this->assertSame('OggS-moi', file_get_contents($this->dir.'/'.$name));
    }

    #[Test]
    public function file_published_before_date_folders_is_still_found_at_root(): void
    {
        $this->useRemoteDisk();
        $storage = app(RecordingStorage::class);
        $name = 'recording-1796996656_9-ab12ab12ab12ab12ab12.ogg';
        Storage::disk(RecordingStorage::DISK)->put($name, 'OggS-cu');

        $this->assertSame($name, $storage->locate($name));
        $this->get('/uploads/recordings/'.$name)->assertRedirect();
        $this->assertTrue($storage->pullIfMissing($name, $this->dir.'/'.$name));
    }

    #[Test]
    public function saved_link_is_direct_storage_link_when_public_link_is_enabled(): void
    {
        $this->useRemoteDisk();
        config(['filesystems.disks.recordings.public_link' => true]);
        $name = 'recording-1796996656_9-ab12ab12ab12ab12ab12.ogg';
        Storage::disk(RecordingStorage::DISK)->put('2026/12/11/'.$name, 'OggS');

        $url = (new RecordingConverter)->getPublicUrl($name);

        $this->assertSame(Storage::disk(RecordingStorage::DISK)->url('2026/12/11/'.$name), $url);
    }

    #[Test]
    public function saved_link_falls_back_to_app_link_when_file_is_not_in_storage_or_public_link_is_off(): void
    {
        $this->useRemoteDisk();
        config(['app.url' => 'https://cti.example.test/']);
        $name = 'recording-1796996656_9-ab12ab12ab12ab12ab12.ogg';
        $appLink = 'https://cti.example.test/uploads/recordings/'.$name;

        config(['filesystems.disks.recordings.public_link' => true]);
        $this->assertSame($appLink, (new RecordingConverter)->getPublicUrl($name), 'Đẩy lên kho lỗi: file chỉ có ở máy chủ');

        config(['filesystems.disks.recordings.public_link' => false]);
        Storage::disk(RecordingStorage::DISK)->put('2026/12/11/'.$name, 'OggS');
        $this->assertSame($appLink, (new RecordingConverter)->getPublicUrl($name), 'Mặc định không lộ link kho');
    }

    #[Test]
    public function s3_public_url_has_no_signature_and_contains_bucket_and_date_folder(): void
    {
        config(['filesystems.disks.recordings' => [
            'driver' => 's3', 'root' => 'recordings', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1',
            'bucket' => 'vcs-callcenter', 'endpoint' => 'https://s3.example.test', 'use_path_style_endpoint' => true, 'throw' => true,
        ]]);
        Storage::forgetDisk(RecordingStorage::DISK);

        $url = Storage::disk(RecordingStorage::DISK)->url('2026/12/11/recording-1796996656_9-ab12ab12ab12ab12ab12.ogg');

        $this->assertSame('https://s3.example.test/vcs-callcenter/recordings/2026/12/11/recording-1796996656_9-ab12ab12ab12ab12ab12.ogg', $url);
        Storage::forgetDisk(RecordingStorage::DISK);
    }

    #[Test]
    public function storage_that_accepts_connections_but_never_answers_is_given_up_after_a_few_seconds(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        config(['filesystems.disks.recordings' => [
            'driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'bucket' => 'vcs-callcenter',
            'endpoint' => 'http://'.stream_socket_get_name($silent, false), 'use_path_style_endpoint' => true, 'throw' => true,
        ]]);
        Storage::forgetDisk(RecordingStorage::DISK);
        $startedAt = microtime(true);

        try {
            app(RecordingStorage::class)->assertReachable();
            $this->fail('Kho không trả lời thì phải báo lỗi');
        } catch (S3Exception) {
            $this->assertLessThan(8, microtime(true) - $startedAt);
        } finally {
            Storage::forgetDisk(RecordingStorage::DISK);
            fclose($silent);
        }
    }

    #[Test]
    public function storage_host_is_known_only_when_public_link_is_enabled(): void
    {
        $this->useRemoteDisk();
        config(['filesystems.disks.recordings.endpoint' => 'https://s3.example.test']);
        $this->assertNull(app(RecordingStorage::class)->publicHost());

        config(['filesystems.disks.recordings.public_link' => true]);
        $this->assertSame('s3.example.test', app(RecordingStorage::class)->publicHost());
    }

    #[Test]
    public function cleanup_removes_old_local_file_only_when_storage_has_the_same_file(): void
    {
        $this->useRemoteDisk();
        $dir = $this->useTemporaryWorkDir();
        $stored = 'recording-1796996656_9-ab12ab12ab12ab12ab12.ogg';
        $missing = 'recording-1796996657_1-ab12ab12ab12ab12ab12.ogg';
        $different = 'recording-1796996658_1-ab12ab12ab12ab12ab12.ogg';
        $recent = 'recording-1796996659_1-ab12ab12ab12ab12ab12.ogg';
        foreach ([$stored, $missing, $different, $recent] as $name) {
            file_put_contents($dir.'/'.$name, 'OggS-day-du');
        }
        foreach ([$stored, $missing, $different] as $name) {
            touch($dir.'/'.$name, time() - 3 * 86400);
        }
        Storage::disk(RecordingStorage::DISK)->put('2026/12/11/'.$stored, 'OggS-day-du');
        Storage::disk(RecordingStorage::DISK)->put('2026/12/11/'.$different, 'OggS');

        $this->artisan('cti:recordings-sync')->assertSuccessful();

        $this->assertFileDoesNotExist($dir.'/'.$stored);
        $this->assertFileExists($dir.'/'.$recent);
        foreach ([$missing, $different, $recent] as $name) {
            $this->assertSame('OggS-day-du', Storage::disk(RecordingStorage::DISK)->get('2026/12/11/'.$name), 'Lần đẩy trước lỗi thì được đẩy lại');
        }
        $this->assertFileDoesNotExist($dir.'/'.$missing, 'Đẩy lại thành công và đã quá hạn giữ');
    }

    #[Test]
    public function longer_copy_in_storage_is_never_replaced_by_a_shorter_local_one(): void
    {
        $this->useRemoteDisk();
        $dir = $this->useTemporaryWorkDir();
        $name = 'recording-1796996656_9-ab12ab12ab12ab12ab12.ogg';
        file_put_contents($dir.'/'.$name, 'OggS-ngan');
        touch($dir.'/'.$name, time() - 3 * 86400);
        Storage::disk(RecordingStorage::DISK)->put('2026/12/11/'.$name, 'OggS-day-du-ca-cuoc-goi');

        app(RecordingStorage::class)->publish($dir.'/'.$name, $name);
        $this->artisan('cti:recordings-sync')->assertSuccessful();

        $this->assertSame('OggS-day-du-ca-cuoc-goi', Storage::disk(RecordingStorage::DISK)->get('2026/12/11/'.$name));
        $this->assertFileDoesNotExist($dir.'/'.$name);
    }

    #[Test]
    public function cleanup_keeps_local_file_when_storage_fails_and_does_nothing_on_local_disk(): void
    {
        $dir = $this->useTemporaryWorkDir();
        $name = 'recording-1796996656_9-ab12ab12ab12ab12ab12.ogg';
        file_put_contents($dir.'/'.$name, 'OggS');
        touch($dir.'/'.$name, time() - 3 * 86400);

        $this->artisan('cti:recordings-sync')->assertSuccessful();
        $this->assertFileExists($dir.'/'.$name);

        config(['filesystems.disks.recordings.driver' => 'fake-remote']);
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andThrow(new \RuntimeException('Kho dừng'));
        Storage::set(RecordingStorage::DISK, $disk);
        $this->artisan('cti:recordings-sync')->assertFailed();
        $this->assertFileExists($dir.'/'.$name);
    }

    private function useTemporaryWorkDir(): string
    {
        $workDir = $this->dir.'/lam-viec';
        mkdir($workDir, 0777, true);
        config(['filesystems.disks.recordings.work_dir' => $workDir]);

        return $workDir;
    }
}
