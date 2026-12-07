<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RecordingConverter;
use App\Services\RecordingStorage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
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
            foreach (['ticket_id', 'customer_phone', 'status', 'recording_url', 'freshdesk_note_id'] as $c) {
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

        config(['app.recording_link_secret' => 'bi-mat-khac']);
        $this->assertNotSame($name, (new RecordingConverter)->oggFilename('1795000001.11'), 'Không có khoá thì không suy ra được tên');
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

    #[Test]
    public function old_link_no_longer_serves_the_file(): void
    {
        $old = $this->seedOldRecording('1795000003.1', '500', '77');
        $this->fakeFreshdeskNote('500', '77', self::APP_URL.'/uploads/recordings/'.$old);

        $this->artisan('cti:recordings-secure-links', ['--apply' => true])->assertSuccessful();

        $this->get('/uploads/recordings/'.$old)->assertNotFound();
    }
}
