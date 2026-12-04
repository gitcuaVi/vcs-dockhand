<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RecordingStorage;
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
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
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
        $this->assertSame(public_path('uploads/recordings'), config('filesystems.disks.recordings.root'));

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
        Storage::disk(RecordingStorage::DISK)->put('recording-7.ogg', 'OggS');

        $this->get('/uploads/recordings/recording-7.ogg')->assertRedirect();
        $this->get('/uploads/recordings/recording-8.ogg')->assertNotFound();
    }
}
