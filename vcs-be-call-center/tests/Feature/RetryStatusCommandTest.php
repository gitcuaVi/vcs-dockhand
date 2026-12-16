<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Lệnh calls:retry-status: xem trạng thái thử lại của Ticket cuộc nhỡ và Private Note ghi âm từ dòng lệnh.
 */
final class RetryStatusCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '0901234567';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(0);
            $t->string('call_uniqueid', 64);
            $t->string('ticket_id')->nullable();
            $t->string('customer_phone')->nullable();
            $t->string('freshdesk_note_id')->nullable();
            $t->string('recording_note_status', 16)->nullable();
            $t->unsignedSmallInteger('recording_note_attempts')->default(0);
            $t->dateTime('recording_note_next_at')->nullable();
            $t->text('recording_note_payload')->nullable();
            $t->string('recording_note_error', 255)->nullable();
            $t->string('missed_ticket_status', 16)->nullable();
            $t->unsignedSmallInteger('missed_ticket_attempts')->default(0);
            $t->dateTime('missed_ticket_next_at')->nullable();
            $t->string('missed_ticket_error', 255)->nullable();
            $t->timestamps();
        });
    }

    private function row(string $callId, array $values): void
    {
        DB::table('call_ticket_associations')->insert($values + [
            'tenant_id' => 1, 'call_uniqueid' => $callId, 'customer_phone' => self::PHONE,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function runStatus(array $options = []): string
    {
        Artisan::call('calls:retry-status', $options);

        return Artisan::output();
    }

    #[Test]
    public function lists_pending_and_failed_items_of_both_kinds(): void
    {
        $this->row('9999000060.1', ['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 3, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 120), 'missed_ticket_error' => 'HTTP 500']);
        $this->row('9999000061.1', ['ticket_id' => '777', 'recording_note_status' => 'pending', 'recording_note_attempts' => 2, 'recording_note_next_at' => date('Y-m-d H:i:s', time() + 60), 'recording_note_error' => 'Freshdesk giới hạn số lệnh gọi (429)']);
        $this->row('9999000062.1', ['missed_ticket_status' => 'failed', 'missed_ticket_attempts' => 7, 'missed_ticket_error' => 'HTTP 500']);

        $output = $this->runStatus();

        $this->assertStringContainsString('9999000060.1', $output);
        $this->assertStringContainsString('9999000061.1', $output);
        $this->assertStringContainsString('9999000062.1', $output);
        $this->assertStringContainsString('Ticket nhỡ', $output);
        $this->assertStringContainsString('Note ghi âm', $output);
        $this->assertStringContainsString('failed', $output);
        $this->assertStringContainsString('429', $output);
    }

    #[Test]
    public function shows_retries_used_out_of_the_shared_maximum(): void
    {
        // Ticket nhỡ đếm cả lần tạo đầu: 3 lần đã thử = 2 lần thử lại; Note đếm riêng số lần thử lại
        $this->row('9999000060.1', ['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 3, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 120)]);
        $this->row('9999000061.1', ['ticket_id' => '777', 'recording_note_status' => 'pending', 'recording_note_attempts' => 4, 'recording_note_next_at' => date('Y-m-d H:i:s', time() + 60)]);

        $output = $this->runStatus();

        $this->assertMatchesRegularExpression('/9999000060\.1.*2\/6/', $output);
        $this->assertMatchesRegularExpression('/9999000061\.1.*4\/6/', $output);
    }

    #[Test]
    public function completed_items_are_hidden_by_default_and_shown_on_request(): void
    {
        $this->row('9999000063.1', ['missed_ticket_status' => 'created', 'missed_ticket_attempts' => 2]);

        $this->assertStringNotContainsString('9999000063.1', $this->runStatus());
        $this->assertStringContainsString('9999000063.1', $this->runStatus(['--status' => 'created']));
        $this->assertStringContainsString('9999000063.1', $this->runStatus(['--status' => 'all']));
    }

    #[Test]
    public function a_missed_call_that_already_got_a_ticket_is_no_longer_listed_as_waiting(): void
    {
        // Agent gán Ticket tay vào cuộc nhỡ đang chờ thử lại: cron bỏ qua dòng này nên không còn "chờ thử lại"
        $this->row('9999000065.1', ['ticket_id' => '888', 'missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 2, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 60)]);
        $this->row('9999000066.1', ['ticket_id' => '889', 'missed_ticket_status' => 'failed', 'missed_ticket_attempts' => 7]);
        $this->row('9999000067.1', ['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 2, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 60)]);

        $output = $this->runStatus();

        $this->assertStringNotContainsString('9999000065.1', $output);
        $this->assertStringNotContainsString('9999000066.1', $output);
        $this->assertStringContainsString('9999000067.1', $output);
        $this->assertMatchesRegularExpression('/Ticket nhỡ: pending 1(?! ·)/u', $output, 'Tổng cũng không tính dòng đã có Ticket');
    }

    #[Test]
    public function a_note_row_keeps_being_listed_even_though_it_has_a_ticket(): void
    {
        $this->row('9999000068.1', ['ticket_id' => '777', 'recording_note_status' => 'pending', 'recording_note_attempts' => 1, 'recording_note_next_at' => date('Y-m-d H:i:s', time() + 60)]);

        $this->assertStringContainsString('9999000068.1', $this->runStatus());
    }

    #[Test]
    public function can_be_narrowed_to_one_kind(): void
    {
        $this->row('9999000060.1', ['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 1, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 30)]);
        $this->row('9999000061.1', ['ticket_id' => '777', 'recording_note_status' => 'pending', 'recording_note_attempts' => 1, 'recording_note_next_at' => date('Y-m-d H:i:s', time() + 30)]);

        $tickets = $this->runStatus(['--type' => 'ticket']);
        $notes = $this->runStatus(['--type' => 'note']);

        $this->assertStringContainsString('9999000060.1', $tickets);
        $this->assertStringNotContainsString('9999000061.1', $tickets);
        $this->assertStringContainsString('9999000061.1', $notes);
        $this->assertStringNotContainsString('9999000060.1', $notes);
    }

    #[Test]
    public function old_items_outside_the_time_window_are_skipped(): void
    {
        $this->row('9999000064.1', ['missed_ticket_status' => 'failed', 'missed_ticket_attempts' => 7, 'updated_at' => date('Y-m-d H:i:s', time() - 3 * 86400)]);

        $this->assertStringNotContainsString('9999000064.1', $this->runStatus());
        $this->assertStringContainsString('9999000064.1', $this->runStatus(['--hours' => 96]));
    }

    #[Test]
    public function never_prints_the_customer_phone_number(): void
    {
        $this->row('9999000060.1', ['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 1, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 30)]);

        $this->assertStringNotContainsString(self::PHONE, $this->runStatus(['--status' => 'all']));
    }

    #[Test]
    public function reports_the_totals_per_kind_and_status(): void
    {
        $this->row('9999000060.1', ['missed_ticket_status' => 'pending', 'missed_ticket_attempts' => 1, 'missed_ticket_next_at' => date('Y-m-d H:i:s', time() + 30)]);
        $this->row('9999000062.1', ['missed_ticket_status' => 'failed', 'missed_ticket_attempts' => 7]);

        $output = $this->runStatus();

        $this->assertMatchesRegularExpression('/Ticket nhỡ:.*pending 1.*failed 1/u', $output);
    }

    #[Test]
    public function says_so_when_there_is_nothing_to_show(): void
    {
        $this->assertStringContainsString('Không có', $this->runStatus());
    }

    #[Test]
    public function warns_instead_of_failing_when_the_tracking_columns_do_not_exist(): void
    {
        Schema::drop('call_ticket_associations');
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->string('call_uniqueid', 64);
            $t->timestamps();
        });

        $this->assertSame(0, Artisan::call('calls:retry-status'));
        $this->assertStringContainsString('migrate', Artisan::output());
    }

    #[Test]
    public function rejects_an_unknown_kind_or_status(): void
    {
        $this->assertSame(1, Artisan::call('calls:retry-status', ['--type' => 'abc']));
        $this->assertSame(1, Artisan::call('calls:retry-status', ['--status' => 'abc']));
    }
}
