<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bảng queue_log của tổng đài (kết nối voice_server_1) và các sự kiện một cuộc gọi ghi khi đi qua hàng đợi
 */
trait WritesQueueLog
{
    protected function createQueueLogTable(): void
    {
        config(['database.connections.voice_server_1' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection('voice_server_1')->create('queue_log', function (Blueprint $t): void {
            $t->increments('id');
            foreach (['time', 'callid', 'queuename', 'agent', 'event', 'data1', 'data2', 'data3'] as $c) {
                $t->string($c)->nullable();
            }
        });
    }

    /**
     * @param  string[]  $events  theo thứ tự xảy ra, vd. ['DID', 'ENTERQUEUE', 'EXITWITHTIMEOUT']
     */
    protected function queueEvents(string $callId, string $queue, array $events, string $at): void
    {
        foreach ($events as $event) {
            DB::connection('voice_server_1')->table('queue_log')->insert([
                'time' => $at, 'callid' => $callId, 'queuename' => $queue, 'event' => $event,
                'agent' => $event === 'CONNECT' ? 'Local/2000@from-queue/n' : 'NONE',
            ]);
        }
    }
}
