<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RecordingConverter;
use App\Services\RecordingLinkSecret;
use App\Services\RecordingStorage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding A2 review DH01: link ghi âm không đoán được.
 * Tên file: recording-<mã cuộc gọi>-<HMAC 20 ký tự>.ogg; lệnh cti:recordings-secure-links đổi tên file cũ,
 * sửa recording_url trong DB và link trong Private Note Freshdesk.
 */
final class ReviewDh01RecordingLinksTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    private const APP_URL = 'https://cti.example.test';

    private const DOMAIN = 'demo.freshdesk.com';

    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        // Thư mục public riêng cho test: lệnh đổi tên không đụng file ghi âm thật của máy
        $this->publicDir = sys_get_temp_dir().'/a2_'.uniqid();
        mkdir($this->publicDir.'/uploads/recordings', 0777, true);
        $this->app->usePublicPath($this->publicDir);
        config(['app.url' => self::APP_URL, 'app.recording_link_secret' => 'bi-mat-thu-nghiem']);

        $this->createMitekTables();
        Schema::table('groups', fn (Blueprint $t) => $t->text('config')->nullable());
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
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->publicDir.'/uploads/recordings/*') ?: []);
        @rmdir($this->publicDir.'/uploads/recordings');
        @rmdir($this->publicDir.'/uploads');
        @rmdir($this->publicDir);
        parent::tearDown();
    }

    private function recordingsDir(): string
    {
        return $this->publicDir.'/uploads/recordings';
    }

    /** File và liên kết theo cách đặt tên cũ (recording-<mã cuộc gọi>.ogg) */
    private function seedOldRecording(string $callId, string $ticketId, string $noteId): string
    {
        $oldName = 'recording-'.str_replace('.', '_', $callId).'.ogg';
        file_put_contents($this->recordingsDir().'/'.$oldName, 'OggS-du-lieu');
        DB::table('call_ticket_associations')->insert([
            'call_uniqueid' => $callId, 'ticket_id' => $ticketId, 'customer_phone' => '0909', 'status' => 'assigned',
            'recording_url' => self::APP_URL.'/uploads/recordings/'.$oldName, 'freshdesk_note_id' => $noteId,
        ]);

        return $oldName;
    }

    private function fakeFreshdeskNote(string $ticketId, string $noteId, string $oldUrl): void
    {
        Http::fake([
            self::DOMAIN."/api/v2/tickets/{$ticketId}/conversations*" => Http::response([
                ['id' => 1, 'body' => '<div>Ghi chú khác</div>'],
                ['id' => (int) $noteId, 'body' => "<div>Ghi âm: <a href=\"{$oldUrl}\">{$oldUrl}</a></div>"],
            ]),
            self::DOMAIN."/api/v2/conversations/{$noteId}" => Http::response(['id' => (int) $noteId]),
        ]);
    }

    #[Test]
    public function new_filename_has_secret_tag_and_keeps_call_id(): void
    {
        $name = (new RecordingConverter)->oggFilename('1795000001.11');

        $this->assertMatchesRegularExpression('/^recording-1795000001_11-[0-9a-f]{20}\.ogg$/', $name);
        $this->assertMatchesRegularExpression(RecordingStorage::FILENAME_PATTERN, $name);
        $this->assertNotSame('recording-1795000001_11.ogg', $name);

        config(['app.recording_link_secret' => 'bi-mat-khac-dai-hon']);
        $this->assertNotSame($name, (new RecordingConverter)->oggFilename('1795000001.11'), 'Không có khoá thì không suy ra được tên');
    }

    // ---------- Khoá riêng bắt buộc ----------

    #[Test]
    public function missing_secret_is_refused_instead_of_falling_back_to_app_key(): void
    {
        config(['app.recording_link_secret' => null]);

        $this->expectException(RuntimeException::class);
        (new RecordingConverter)->oggFilename('1795000001.11');
    }

    #[Test]
    public function too_short_secret_is_refused(): void
    {
        config(['app.recording_link_secret' => 'ngan']);

        $this->expectException(RuntimeException::class);
        (new RecordingConverter)->oggFilename('1795000001.11');
    }

    #[Test]
    public function kill_switch_falls_back_to_app_key_with_a_warning(): void
    {
        RecordingLinkSecret::resetWarning();
        config(['app.recording_link_secret' => null, 'app.recording_link_secret_required' => false]);
        Log::spy();

        $name = (new RecordingConverter)->oggFilename('1795000001.11');

        $this->assertSame(RecordingConverter::oggFilenameForSafeId('1795000001_11', (string) config('app.key')), $name);
        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function secure_links_command_refuses_to_run_without_a_secret(): void
    {
        config(['app.recording_link_secret' => null]);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertFailed();
    }

    // ---------- Đổi khoá: file đã có mã theo khoá cũ ----------

    /** File và liên kết đã có mã kiểm tra theo khoá cũ (khoá đã dùng trước khi đổi) */
    private function seedRecordingTaggedWith(string $oldSecret, string $callId, string $ticketId, string $noteId): string
    {
        $name = RecordingConverter::oggFilenameForSafeId(str_replace('.', '_', $callId), $oldSecret);
        file_put_contents($this->recordingsDir().'/'.$name, 'OggS-du-lieu');
        DB::table('call_ticket_associations')->insert([
            'call_uniqueid' => $callId, 'ticket_id' => $ticketId, 'customer_phone' => '0909', 'status' => 'assigned',
            'recording_url' => self::APP_URL.'/uploads/recordings/'.$name, 'freshdesk_note_id' => $noteId,
        ]);

        return $name;
    }

    #[Test]
    public function apply_replaces_tag_made_with_app_key_by_tag_of_the_new_secret_without_double_tag(): void
    {
        $old = $this->seedRecordingTaggedWith((string) config('app.key'), '1795000007.1', '500', '77');
        $newName = (new RecordingConverter)->oggFilename('1795000007.1');
        $this->fakeFreshdeskNote('500', '77', self::APP_URL.'/uploads/recordings/'.$old);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        $this->assertMatchesRegularExpression('/^recording-1795000007_1-[0-9a-f]{20}\.ogg$/', $newName);
        $this->assertSame([$newName], array_map('basename', glob($this->recordingsDir().'/*.ogg')));
        $this->assertSame(self::APP_URL.'/uploads/recordings/'.$newName, DB::table('call_ticket_associations')->value('recording_url'));
        Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'PUT' && str_contains((string) $r['body'], $newName));
    }

    #[Test]
    public function apply_uses_the_previous_secret_setting_when_given(): void
    {
        $previous = 'khoa-cu-truoc-day-0123456789';
        config(['app.recording_link_previous_secret' => $previous]);
        $old = $this->seedRecordingTaggedWith($previous, '1795000008.1', '501', '78');
        $newName = (new RecordingConverter)->oggFilename('1795000008.1');
        $this->fakeFreshdeskNote('501', '78', self::APP_URL.'/uploads/recordings/'.$old);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        $this->assertFileExists($this->recordingsDir().'/'.$newName);
        $this->assertFileDoesNotExist($this->recordingsDir().'/'.$old);
    }

    #[Test]
    public function file_with_a_tag_of_no_known_secret_is_left_untouched(): void
    {
        $old = $this->seedRecordingTaggedWith('khoa-la-khong-ai-biet-0123456789', '1795000009.1', '502', '79');
        $this->fakeFreshdeskNote('502', '79', self::APP_URL.'/uploads/recordings/'.$old);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        $this->assertSame([$old], array_map('basename', glob($this->recordingsDir().'/*.ogg')), 'Không đổi tên, không nối thêm mã thứ hai');
        Http::assertNotSent(fn (HttpRequest $r): bool => $r->method() === 'PUT');
    }

    #[Test]
    public function dry_run_does_not_rename_a_file_tagged_with_the_old_secret(): void
    {
        $old = $this->seedRecordingTaggedWith((string) config('app.key'), '1795000010.1', '503', '80');
        $this->fakeFreshdeskNote('503', '80', self::APP_URL.'/uploads/recordings/'.$old);

        $this->artisan('cti:recordings-secure-links')->assertSuccessful();

        $this->assertFileExists($this->recordingsDir().'/'.$old);
        Http::assertNotSent(fn (HttpRequest $r): bool => $r->method() === 'PUT');
    }

    #[Test]
    public function dry_run_changes_nothing(): void
    {
        $old = $this->seedOldRecording('1795000003.1', '500', '77');
        $oldUrl = self::APP_URL.'/uploads/recordings/'.$old;
        $this->fakeFreshdeskNote('500', '77', $oldUrl);

        $this->artisan('cti:recordings-secure-links')->assertSuccessful();

        $this->assertFileExists($this->recordingsDir().'/'.$old);
        $this->assertSame($oldUrl, DB::table('call_ticket_associations')->value('recording_url'));
        Http::assertNotSent(fn (HttpRequest $r): bool => $r->method() === 'PUT');
    }

    #[Test]
    public function apply_renames_file_updates_link_and_freshdesk_note(): void
    {
        $old = $this->seedOldRecording('1795000003.1', '500', '77');
        $oldUrl = self::APP_URL.'/uploads/recordings/'.$old;
        $newName = (new RecordingConverter)->oggFilename('1795000003.1');
        $newUrl = self::APP_URL.'/uploads/recordings/'.$newName;
        $this->fakeFreshdeskNote('500', '77', $oldUrl);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        $this->assertFileDoesNotExist($this->recordingsDir().'/'.$old);
        $this->assertSame('OggS-du-lieu', file_get_contents($this->recordingsDir().'/'.$newName));
        $this->assertSame($newUrl, DB::table('call_ticket_associations')->value('recording_url'));
        Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/api/v2/conversations/77')
            && str_contains((string) $r['body'], $newUrl)
            && ! str_contains((string) $r['body'], $oldUrl));
    }

    #[Test]
    public function second_run_has_nothing_to_do(): void
    {
        $old = $this->seedOldRecording('1795000003.1', '500', '77');
        $this->fakeFreshdeskNote('500', '77', self::APP_URL.'/uploads/recordings/'.$old);
        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        Http::fake();
        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        Http::assertNotSent(fn (HttpRequest $r): bool => $r->method() === 'PUT');
        $this->assertCount(1, glob($this->recordingsDir().'/*.ogg'));
    }

    // ---------- N8: Note lỗi được thử lại; tên file có _ / % ----------

    /** Freshdesk liệt kê Note bình thường nhưng từ chối sửa (HTTP 500) */
    private function fakeFreshdeskRefusingEdit(string $ticketId, string $noteId, string $oldUrl): void
    {
        Http::swap(new HttpFactory);
        Http::fake([
            self::DOMAIN."/api/v2/tickets/{$ticketId}/conversations*" => Http::response([
                ['id' => (int) $noteId, 'body' => "<div>Ghi âm: <a href=\"{$oldUrl}\">{$oldUrl}</a></div>"],
            ]),
            self::DOMAIN."/api/v2/conversations/{$noteId}" => Http::response(['description' => 'loi'], 500),
        ]);
    }

    #[Test]
    public function a_note_that_failed_is_remembered_and_fixed_by_the_next_run(): void
    {
        $old = $this->seedOldRecording('1795000020.1', '600', '90');
        $oldUrl = self::APP_URL.'/uploads/recordings/'.$old;
        $newUrl = self::APP_URL.'/uploads/recordings/'.(new RecordingConverter)->oggFilename('1795000020.1');
        $this->fakeFreshdeskRefusingEdit('600', '90', $oldUrl);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertFailed();

        $row = DB::table('call_ticket_associations')->first();
        $this->assertSame($newUrl, $row->recording_url, 'File và link CSDL đã đổi');
        $this->assertSame($oldUrl, $row->recording_note_old_url, 'Nhớ link cũ còn nằm trong Note');

        // Lần chạy sau: file đã đổi tên nên không còn file nào cần đổi, nhưng Note vẫn được thử lại
        Cache::flush();
        Http::swap(new HttpFactory);
        $this->fakeFreshdeskNote('600', '90', $oldUrl);
        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'PUT'
            && str_ends_with($r->url(), '/api/v2/conversations/90')
            && str_contains((string) $r['body'], $newUrl)
            && ! str_contains((string) $r['body'], $oldUrl));
        $this->assertNull(DB::table('call_ticket_associations')->value('recording_note_old_url'));
    }

    #[Test]
    public function a_note_fixed_on_the_first_run_leaves_no_pending_mark(): void
    {
        $old = $this->seedOldRecording('1795000021.1', '601', '91');
        $this->fakeFreshdeskNote('601', '91', self::APP_URL.'/uploads/recordings/'.$old);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        $this->assertNull(DB::table('call_ticket_associations')->value('recording_note_old_url'));
    }

    #[Test]
    public function the_retry_does_not_touch_notes_that_are_already_done(): void
    {
        $old = $this->seedOldRecording('1795000022.1', '602', '92');
        $this->fakeFreshdeskNote('602', '92', self::APP_URL.'/uploads/recordings/'.$old);
        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        Http::swap(new HttpFactory);
        Http::fake();
        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_failed_note_is_not_retried_twice_in_the_same_run(): void
    {
        $old = $this->seedOldRecording('1795000023.1', '603', '93');
        $this->fakeFreshdeskRefusingEdit('603', '93', self::APP_URL.'/uploads/recordings/'.$old);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertFailed();

        Http::assertSentCount(2); // 1 lần liệt kê Note + 1 lần sửa; không thử lại ngay trong cùng lần
    }

    #[Test]
    public function dry_run_lists_pending_notes_without_changing_them(): void
    {
        $old = $this->seedOldRecording('1795000024.1', '604', '94');
        $oldUrl = self::APP_URL.'/uploads/recordings/'.$old;
        $this->fakeFreshdeskRefusingEdit('604', '94', $oldUrl);
        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertFailed();
        Cache::flush();
        Http::swap(new HttpFactory);
        $this->fakeFreshdeskNote('604', '94', $oldUrl);

        $this->artisan('cti:recordings-secure-links')->assertSuccessful();

        Http::assertNotSent(fn (HttpRequest $r): bool => $r->method() === 'PUT');
        $this->assertSame($oldUrl, DB::table('call_ticket_associations')->value('recording_note_old_url'), 'Chạy thử không xóa dấu');
    }

    #[Test]
    public function the_command_still_works_before_the_migration_adds_the_column(): void
    {
        Schema::table('call_ticket_associations', fn (Blueprint $t) => $t->dropColumn('recording_note_old_url'));
        $old = $this->seedOldRecording('1795000025.1', '605', '95');
        $this->fakeFreshdeskNote('605', '95', self::APP_URL.'/uploads/recordings/'.$old);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        Http::assertSent(fn (HttpRequest $r): bool => $r->method() === 'PUT');
    }

    #[Test]
    public function underscore_in_a_file_name_does_not_match_other_files(): void
    {
        // "_" là ký tự đại diện của LIKE: recording-callA_1.ogg không được khớp liên kết của recording-callAx1.ogg
        $first = $this->seedOldRecording('callA_1', '610', '100');
        $second = $this->seedOldRecording('callAx1', '611', '101');
        $this->fakeFreshdeskNote('610', '100', self::APP_URL.'/uploads/recordings/'.$first);
        $this->fakeFreshdeskNote('611', '101', self::APP_URL.'/uploads/recordings/'.$second);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        $firstNew = (new RecordingConverter)->oggFilename('callA_1');
        $secondNew = (new RecordingConverter)->oggFilename('callAx1');
        $this->assertSame(self::APP_URL.'/uploads/recordings/'.$firstNew, DB::table('call_ticket_associations')->where('call_uniqueid', 'callA_1')->value('recording_url'));
        $this->assertSame(self::APP_URL.'/uploads/recordings/'.$secondNew, DB::table('call_ticket_associations')->where('call_uniqueid', 'callAx1')->value('recording_url'));
    }

    #[Test]
    public function old_link_no_longer_serves_the_file(): void
    {
        $old = $this->seedOldRecording('1795000003.1', '500', '77');
        $this->fakeFreshdeskNote('500', '77', self::APP_URL.'/uploads/recordings/'.$old);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        $this->get('/uploads/recordings/'.$old)->assertNotFound();
    }
}
