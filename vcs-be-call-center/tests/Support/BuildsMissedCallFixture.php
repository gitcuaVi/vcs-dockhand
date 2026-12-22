<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dữ liệu dùng chung cho test logic cuộc nhỡ (processMissedCallLogic): hai tenant, mỗi tenant một Freshdesk riêng,
 * CDR tổng đài, blacklist, ca trực và bảng liên kết cuộc gọi. Freshdesk được giả bằng FakeFreshdeskCallTicketController.
 */
trait BuildsMissedCallFixture
{
    use CreatesMitekTables;
    use FakesDatabaseLocks;

    protected const PHONE = '0901234567';

    protected const CALL_TIME = '2026-12-01 12:30:00';

    protected FakeFreshdeskCallTicketController $controller;

    protected function setUpMissedCallFixture(): void
    {
        Cache::flush();
        $this->createMitekTables();
        $this->registerDatabaseLocks();
        Schema::table('groups', function (Blueprint $t): void {
            $t->text('config')->nullable();
        });
        $this->seedTenantAndAgent('cti_admin');
        DB::table('groups')->where('id', 1)->update(['config' => json_encode(['domain' => 'one.freshdesk.com', 'api_key' => 'khoa-1'])]);
        DB::table('groups')->where('id', 2)->update(['config' => json_encode(['domain' => 'two.freshdesk.com', 'api_key' => 'khoa-2'])]);

        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(0);
            $t->string('call_uniqueid', 64);
            $t->unique(['tenant_id', 'call_uniqueid']); // finding A4: duy nhất theo tenant
            foreach (['ticket_id', 'previous_ticket_id', 'ticket_subject', 'contact_id', 'contact_name', 'customer_phone', 'direction',
                'agent_extension', 'agent_name', 'recording_url', 'missed_reason', 'status', 'reassign_reason', 'reassigned_by', 'freshdesk_note_id'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('duration_seconds')->default(0);
            $t->boolean('is_missed_call')->default(false);
            $t->timestamps();
        });
        Schema::create('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            foreach (['status', 'extensions', 'queues', 'hotline_number', 'fixed_number'] as $c) {
                $t->text($c)->nullable();
            }
        });
        Schema::create('customer_blacklist', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->string('phone', 12);
            $t->string('calltype', 50)->default('in');
            $t->integer('is_blacklist')->nullable();
            $t->string('reason')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('cti_report_shifts', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedInteger('shift_order');
            $t->string('shift_name');
            $t->string('start_time');
            $t->string('end_time');
        });
        config(['database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            foreach (['uniqueid', 'linkedid', 'src', 'dst', 'channel', 'dstchannel', 'dcontext', 'lastapp', 'disposition'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('calldate')->nullable();
            $t->integer('billsec')->default(0);
        });

        $this->controller = new FakeFreshdeskCallTicketController;
    }

    /**
     * @return array<string, mixed>
     */
    protected function missed(string $callId = '9999000030.1', int $tenantId = 1, string $phone = self::PHONE): array
    {
        return $this->controller->processMissedCallLogic($tenantId, $callId, $phone, '20000', 'NO ANSWER', self::CALL_TIME);
    }

    protected function previousMissedTicket(int $tenantId, string $callId, string $ticketId, string $createdAt = '2026-12-01 12:00:00'): void
    {
        DB::table('call_ticket_associations')->insert([
            'tenant_id' => $tenantId, 'call_uniqueid' => $callId, 'ticket_id' => $ticketId,
            'ticket_subject' => '1 cuộc gọi nhỡ từ '.self::PHONE, 'customer_phone' => self::PHONE,
            'is_missed_call' => 1, 'status' => 'assigned', 'created_at' => $createdAt,
        ]);
    }

    protected function answeredCdr(string $uniqueId, string $callDate, string $dstChannel = 'PJSIP/2000-0001'): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            'uniqueid' => $uniqueId, 'linkedid' => $uniqueId, 'src' => self::PHONE, 'dst' => '2000', 'dstchannel' => $dstChannel,
            'disposition' => 'ANSWERED', 'billsec' => 30, 'calldate' => $callDate,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function lastTicketPayload(string $domain): array
    {
        $posts = $this->controller->requests('POST', '#^https://'.preg_quote($domain, '#').'/api/v2/tickets$#');

        return $posts === [] ? [] : (array) json_decode((string) end($posts)['data'], true);
    }
}
