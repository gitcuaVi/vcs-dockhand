<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RecordingArchive;
use App\Services\RecordingConverter;
use App\Services\RecordingStorage;
use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Lệnh cti:recordings-archive: đẩy mọi ghi âm đã xong của tổng đài lên kho S3 rồi đánh dấu.
 * Dấu 'stored' cho phép tổng đài xóa file WAV gốc, nên chỉ được đánh khi kho chắc chắn giữ đủ nội dung.
 */
final class ArchiveRecordingsTest extends TestCase
{
    private const STARTED_AT = 1795000001;

    private const CALL = self::STARTED_AT.'.11';

    /** Thư mục monitor của tổng đài */
    private string $monitor;

    /** Bộ chuyển đổi thật (sox), chỉ thay bước tải qua HTTP bằng chép file từ $monitor */
    private RecordingConverter $converter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
        Sleep::fake();
        $this->monitor = sys_get_temp_dir().'/monitor_'.uniqid();
        $this->converter = $this->converterReadingFrom($this->monitor);
        $this->app->instance(RecordingConverter::class, $this->converter);
        config([
            'app.recording_url' => 'http://tong-dai.test/ghi-am/',
            'filesystems.disks.recordings.driver' => 'fake-remote',
            'database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        Storage::fake(RecordingStorage::DISK);
        Schema::connection('asteriskcdrdb')->create('recording_archive', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('path')->unique();
            $t->string('call_id', 100);
            $t->unsignedBigInteger('wav_bytes');
            $t->string('status', 16)->default('pending');
            $t->string('ogg_file')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->dateTime('retry_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->monitor);
        parent::tearDown();
    }

    private function converterReadingFrom(string $monitor): RecordingConverter
    {
        return new class($monitor) extends RecordingConverter
        {
            /** @var array<int, string> */
            public array $downloads = [];

            /** Việc xảy ra trên tổng đài ngay sau khi CTI tải xong một file */
            public ?Closure $afterDownload = null;

            public function __construct(private readonly string $monitor) {}

            public function downloadRecording($url, $destinationPath, ?int $timeoutSeconds = null): bool
            {
                $path = rawurldecode(substr((string) $url, strlen('http://tong-dai.test/ghi-am/')));
                $this->downloads[] = $path;
                $isCopied = is_file("{$this->monitor}/{$path}") && copy("{$this->monitor}/{$path}", $destinationPath);
                if ($this->afterDownload !== null) {
                    ($this->afterDownload)();
                }

                return $isCopied;
            }
        };
    }

    /** File WAV như Asterisk ghi (PCM 16 bit, 8 kHz, một kênh), trả về đường dẫn trong thư mục monitor */
    private function record(string $path, int $seconds): string
    {
        File::ensureDirectoryExists(dirname("{$this->monitor}/{$path}"));
        exec(sprintf('sox -n -r 8000 -c 1 -b 16 %s synth %d sine 440 2>&1', escapeshellarg("{$this->monitor}/{$path}"), $seconds), $output, $exitCode);
        $this->assertSame(0, $exitCode, implode(' ', $output));

        return $path;
    }

    /**
     * Dòng mà tổng đài thêm khi thấy file đã ghi xong
     *
     * @param  array<string, mixed>  $override
     */
    private function listed(string $path, string $callId = self::CALL, array $override = []): int
    {
        return (int) $this->table()->insertGetId($override + [
            'path' => $path, 'call_id' => $callId, 'wav_bytes' => (int) @filesize("{$this->monitor}/{$path}"),
        ]);
    }

    private function table(): Builder
    {
        return DB::connection('asteriskcdrdb')->table('recording_archive');
    }

    private function row(int $id): object
    {
        return $this->table()->where('id', $id)->first();
    }

    private function store(): Filesystem
    {
        return Storage::disk(RecordingStorage::DISK);
    }

    private function key(string $id): string
    {
        return app(RecordingStorage::class)->key($this->converter->oggFilename($id));
    }

    private function storedSeconds(string $id): ?int
    {
        return $this->converter->getAudioDuration($this->store()->path($this->key($id)));
    }

    // ---------- đẩy và đánh dấu ----------

    #[Test]
    public function every_finished_recording_is_pushed_then_marked_once(): void
    {
        $first = $this->listed($this->record('2026/11/18/20261118-190641-'.self::CALL.'-in-2999-0901234567.wav', 2));
        $second = $this->listed($this->record('2026/11/18/goi ra #2-1795000002.12.wav', 1), '1795000002.12');

        $this->artisan('cti:recordings-archive')->expectsOutput('Đã đẩy: 2, lỗi: 0, còn chờ: 0')->assertSuccessful();
        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $this->assertSame('stored', $this->row($first)->status);
        $this->assertSame($this->converter->oggFilename(self::CALL), $this->row($first)->ogg_file);
        $this->assertSame('stored', $this->row($second)->status);
        $this->assertSame(2, $this->storedSeconds(self::CALL));
        $this->assertSame(1, $this->storedSeconds('1795000002.12'));
        $this->assertCount(2, $this->converter->downloads, 'File đã đánh dấu thì không tải lại');
        $this->assertSame([], glob(sys_get_temp_dir().'/archive_*'), 'Không để lại file tạm');
    }

    #[Test]
    public function recording_cut_off_by_a_pbx_crash_is_pushed_in_full(): void
    {
        $path = $this->record('2026/11/18/'.self::CALL.'.wav', 3);
        $file = fopen("{$this->monitor}/{$path}", 'r+b');
        foreach ([4, 40] as $lengthOffset) {
            fseek($file, $lengthOffset);
            fwrite($file, pack('V', 0));
        }
        fclose($file);
        $this->assertSame(0, $this->converter->getAudioDuration("{$this->monitor}/{$path}"), 'Phần đầu file ghi độ dài 0');
        $id = $this->listed($path);

        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $this->assertSame('stored', $this->row($id)->status);
        $this->assertSame(3, $this->storedSeconds(self::CALL));
    }

    #[Test]
    public function conference_recording_is_pushed_into_the_folder_of_its_day(): void
    {
        $id = $this->listed($this->record('confbridge-conf_2998-'.self::STARTED_AT.'.wav', 1), self::STARTED_AT.'.0-conf_2998');

        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $name = (string) $this->row($id)->ogg_file;
        $this->assertStringStartsWith('recording-'.self::STARTED_AT.'_0-conf_2998-', $name);
        $this->assertMatchesRegularExpression(RecordingStorage::FILENAME_PATTERN, $name);
        $this->store()->assertExists(date('Y/m/d/', self::STARTED_AT).$name);
    }

    #[Test]
    public function call_past_the_retention_period_is_marked_without_being_pushed(): void
    {
        config(['filesystems.disks.recordings.retention_days' => 180]);
        $callId = (time() - 181 * 86400).'.5';
        $id = $this->listed($this->record("{$callId}.wav", 1), $callId);

        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $this->assertSame('expired', $this->row($id)->status);
        $this->assertSame([], $this->converter->downloads);
        $this->assertSame([], $this->store()->allFiles());
    }

    #[Test]
    public function nothing_happens_when_recordings_are_kept_on_the_server(): void
    {
        config(['filesystems.disks.recordings.driver' => 'local']);
        $id = $this->listed($this->record(self::CALL.'.wav', 1));

        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $this->assertSame('pending', $this->row($id)->status);
        $this->assertSame([], $this->converter->downloads);
    }

    // ---------- lỗi thì không đánh dấu ----------

    #[Test]
    public function recording_that_cannot_be_converted_in_full_is_not_marked(): void
    {
        $missing = $this->listed('khong-con-file-1795000003.1.wav', '1795000003.1', ['wav_bytes' => 32044]);
        $shorter = $this->listed($this->record('tai-thieu-1795000004.1.wav', 1), '1795000004.1', ['wav_bytes' => 99999]);
        $this->artisan('cti:recordings-archive')->assertFailed();

        file_put_contents("{$this->monitor}/hong-1795000005.1.wav", random_bytes(5000));
        $broken = $this->listed('hong-1795000005.1.wav', '1795000005.1');
        // Phần đầu file khai ít byte mỗi giây hơn thật: bản OGG ngắn hơn thời lượng tính theo kích thước file
        $path = $this->record('thieu-doan-cuoi-1795000006.1.wav', 4);
        $file = fopen("{$this->monitor}/{$path}", 'r+b');
        fseek($file, 28);
        fwrite($file, pack('V', 8000));
        fclose($file);
        $cut = $this->listed($path, '1795000006.1');
        $this->artisan('cti:recordings-archive')->assertFailed();

        foreach ([$missing, $shorter, $broken, $cut] as $id) {
            $this->assertSame('pending', $this->row($id)->status);
            $this->assertSame(1, $this->row($id)->attempts);
        }
        $this->assertSame([], $this->store()->allFiles());
        $this->assertSame([], glob(sys_get_temp_dir().'/archive_*'));
    }

    #[Test]
    public function failed_recording_is_tried_again_later_and_waits_longer_each_time(): void
    {
        $path = '2026/11/18/'.self::CALL.'.wav';
        $id = $this->listed($path, self::CALL, ['wav_bytes' => 16044]);
        $this->artisan('cti:recordings-archive')->assertFailed();
        $this->record($path, 1);

        $this->travel(59)->seconds();
        $this->artisan('cti:recordings-archive')->assertSuccessful();
        $this->assertSame('pending', $this->row($id)->status, 'Chưa tới giờ hẹn');
        $this->travel(1)->seconds();
        $this->artisan('cti:recordings-archive')->assertSuccessful();
        $this->assertSame('stored', $this->row($id)->status);

        foreach ([3 => 8, 6 => 60, 500 => 60] as $attempts => $minutes) {
            $this->table()->where('id', $id)->update(['status' => 'pending', 'attempts' => $attempts, 'retry_at' => null]);
            $this->assertTrue(app(RecordingArchive::class)->claim($this->row($id)));
            $this->assertSame(now()->addMinutes($minutes)->format('Y-m-d H:i:s'), $this->row($id)->retry_at);
        }
    }

    #[Test]
    public function nothing_is_claimed_while_the_store_is_down_and_the_alert_is_not_repeated_every_minute(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andThrow(new RuntimeException('Kho dừng'));
        Storage::set(RecordingStorage::DISK, $disk);
        $id = $this->listed($this->record(self::CALL.'.wav', 1));
        Log::spy();

        $this->artisan('cti:recordings-archive')->expectsOutput('Kho S3 không truy cập được')->assertFailed();
        $this->artisan('cti:recordings-archive')->assertFailed();

        $this->assertSame(0, $this->row($id)->attempts);
        $this->assertSame([], $this->converter->downloads);
        Log::shouldHaveReceived('error')->once();
        Schema::connection('asteriskcdrdb')->drop('recording_archive');
        $this->artisan('cti:recordings-archive')->assertFailed();
        Log::shouldHaveReceived('error')->twice();
    }

    #[Test]
    public function run_stops_after_three_failures_in_a_row(): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andReturnFalse();
        $disk->shouldReceive('writeStream')->times(3)->andThrow(new RuntimeException('Kho đầy'));
        Storage::set(RecordingStorage::DISK, $disk);
        foreach (range(1, 5) as $i) {
            $this->listed($this->record("179500000{$i}.1.wav", 1), "179500000{$i}.1");
        }

        $this->artisan('cti:recordings-archive')->expectsOutput('Đã đẩy: 0, lỗi: 3, còn chờ: 5')->assertFailed();

        $this->assertSame([1, 1, 1, 0, 0], $this->table()->orderBy('id')->pluck('attempts')->all());
    }

    #[Test]
    public function recording_that_grew_while_being_pushed_is_pushed_again(): void
    {
        $path = $this->record(self::CALL.'.wav', 1);
        $id = $this->listed($path);
        $this->converter->afterDownload = function () use ($path, $id): void {
            $this->record($path, 3);
            $this->table()->where('id', $id)->update(['wav_bytes' => filesize("{$this->monitor}/{$path}")]);
        };
        $this->artisan('cti:recordings-archive')->assertFailed();
        $this->assertSame('pending', $this->row($id)->status);

        $this->converter->afterDownload = null;
        $this->travel(1)->minutes();
        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $this->assertSame('stored', $this->row($id)->status);
        $this->assertSame(3, $this->storedSeconds(self::CALL));
    }

    #[Test]
    public function recording_overwritten_in_the_store_right_after_the_push_is_pushed_again(): void
    {
        $id = $this->listed($this->record(self::CALL.'.wav', 2));
        $isOverwritten = false;
        Sleep::whenFakingSleep(function () use (&$isOverwritten): void {
            if (! $isOverwritten) {
                $this->store()->put($this->key(self::CALL), 'OggS-doan-sau');
                $isOverwritten = true;
            }
        });

        $this->artisan('cti:recordings-archive')->assertFailed();
        $this->assertSame('pending', $this->row($id)->status);
        $this->travel(1)->minutes();
        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $this->assertSame('stored', $this->row($id)->status);
        $this->assertSame(2, $this->storedSeconds(self::CALL));
    }

    // ---------- nhiều file của cùng một cuộc gọi (chuyển máy trực tiếp) ----------

    #[Test]
    public function longest_recording_of_the_call_gets_the_name_used_for_playback(): void
    {
        $part = $this->listed($this->record('20261118-190641-'.self::CALL.'-in-2999.wav', 1));
        $whole = $this->listed($this->record('20261118-190641-'.self::CALL.'-in-2998.wav', 3));

        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $this->assertSame(3, $this->storedSeconds(self::CALL));
        $this->assertSame(1, $this->storedSeconds(self::CALL."_{$part}"));
        $this->assertSame(['stored', 'stored'], $this->table()->pluck('status')->all());
        $this->assertNotSame($this->row($part)->ogg_file, $this->row($whole)->ogg_file);
    }

    #[Test]
    public function part_pushed_first_moves_to_its_own_name_when_the_whole_call_arrives(): void
    {
        $part = $this->listed($this->record('20261118-190641-'.self::CALL.'-in-2999.wav', 1));
        $this->artisan('cti:recordings-archive')->assertSuccessful();
        $this->assertSame(1, $this->storedSeconds(self::CALL));
        $whole = $this->listed($this->record('20261118-190641-'.self::CALL.'-in-2998.wav', 3));

        $this->artisan('cti:recordings-archive')->assertSuccessful();
        $this->assertSame('pending', $this->row($part)->status, 'Tên cũ đã chứa file khác: chưa được xóa file gốc này');
        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $this->assertSame('stored', $this->row($part)->status);
        $this->assertSame('stored', $this->row($whole)->status);
        $this->assertSame(3, $this->storedSeconds(self::CALL));
        $this->assertSame(1, $this->storedSeconds(self::CALL."_{$part}"));
    }

    #[Test]
    public function copy_made_during_the_call_is_replaced_but_a_longer_copy_never_is(): void
    {
        $this->store()->put($this->key(self::CALL), 'OggS-ban-tao-luc-dang-goi');
        $this->store()->put($this->key('1795000002.12'), $longer = 'OggS'.str_repeat('x', 200000));
        $this->listed($this->record(self::CALL.'.wav', 2));
        $second = $this->listed($this->record('1795000002.12.wav', 2), '1795000002.12');

        $this->artisan('cti:recordings-archive')->assertSuccessful();

        $this->assertSame(2, $this->storedSeconds(self::CALL));
        $this->assertSame($longer, $this->store()->get($this->key('1795000002.12')));
        $this->assertSame(2, $this->storedSeconds("1795000002.12_{$second}"));
    }

    // ---------- lịch chạy ----------

    #[Test]
    public function new_recordings_go_first_and_no_file_is_taken_near_the_end_of_the_minute(): void
    {
        $retried = $this->listed($this->record('1795000001.1.wav', 1), '1795000001.1', ['attempts' => 4]);
        $new = [];
        foreach ([2, 3] as $i) {
            $new[] = $this->listed($this->record("179500000{$i}.1.wav", 1), "179500000{$i}.1");
        }

        $this->travel(50)->seconds();
        $this->artisan('cti:recordings-archive')->expectsOutput('Đã đẩy: 1, lỗi: 0, còn chờ: 2')->assertSuccessful();
        $this->assertSame('stored', $this->row($new[0])->status);
        $this->travel(10)->seconds();
        $this->artisan('cti:recordings-archive')->expectsOutput('Đã đẩy: 2, lỗi: 0, còn chờ: 0')->assertSuccessful();
        $this->assertSame('stored', $this->row($retried)->status);
    }

    #[Test]
    public function recording_already_taken_by_another_run_is_skipped(): void
    {
        $this->listed(self::CALL.'.wav');
        [$file] = app(RecordingArchive::class)->due(10);

        $this->assertTrue(app(RecordingArchive::class)->claim($file));
        $this->assertFalse(app(RecordingArchive::class)->claim($file));
    }

    private function scheduledJob(): Event
    {
        $events = app(Schedule::class)->events();

        return end($events);
    }

    #[Test]
    public function it_runs_every_minute_after_all_other_jobs(): void
    {
        $last = $this->scheduledJob();

        $this->assertSame('cti:recordings-archive', $last->description);
        $this->assertSame('* * * * *', $last->expression);
        $this->assertTrue($last->withoutOverlapping);
    }

    #[Test]
    public function scheduled_run_writes_its_alert_to_the_log_of_the_scheduler_and_is_not_reported_as_crashed(): void
    {
        $this->listed(self::CALL.'.wav');
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('exists')->andThrow(new RuntimeException('Kho dừng'));
        Storage::set(RecordingStorage::DISK, $disk);
        Log::spy();
        $job = $this->scheduledJob();

        $job->run($this->app);

        Log::shouldHaveReceived('error')->once();
        $this->assertSame(0, $job->exitCode, 'Khác 0 thì Laravel ghi thêm một lỗi mỗi phút');
    }
}
