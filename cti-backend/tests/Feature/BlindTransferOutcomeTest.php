<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CallFlowService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Kết quả chuyển trực tiếp theo CDR (dữ liệu mô phỏng theo các cuộc thật 28/11/2026):
 * - máy đích nghe / không nghe: có chặng Local/<đích>@from-internal-xfer
 * - máy đích bận: không có chặng của máy đích, chỉ dòng của máy chuyển (dstchannel) BUSY
 */
final class BlindTransferOutcomeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.asteriskcdrdb' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection('asteriskcdrdb')->create('cdr', function (Blueprint $t): void {
            $t->string('linkedid');
            $t->string('channel');
            $t->string('dstchannel')->nullable();
            $t->string('disposition');
            $t->integer('billsec')->default(0);
        });
    }

    #[Test]
    public function busy_target_is_not_answered_instead_of_pending(): void
    {
        // Cuộc 09:13: 2001 chuyển cho 2002 đang bận -> BUSY ngay, không có chặng của 2002
        $this->cdr('L.218', 'Local/2001@from-queue-00000359;2', 'Local/2002@from-internal-xfer-0000035e;1', 'BUSY');

        $this->assertSame(CallFlowService::TRANSFER_OUTCOME_NOT_ANSWERED, CallFlowService::blindTransferTargetOutcome('L.218', '2002'));
        $this->assertSame('BUSY', CallFlowService::blindTransferRejectedDisposition('L.218', '2002'));
    }

    #[Test]
    public function no_cdr_yet_is_still_pending(): void
    {
        $this->cdr('L.1', 'Local/2001@from-queue-1;2', 'PJSIP/2001-1', 'ANSWERED', 10);

        $this->assertSame(CallFlowService::TRANSFER_OUTCOME_PENDING, CallFlowService::blindTransferTargetOutcome('L.1', '2002'));
    }

    #[Test]
    public function target_leg_decides_answered_or_not(): void
    {
        // Cuộc 08:49: 2001 đổ chuông 45 giây không nghe (dòng máy chuyển FAILED + chặng máy đích NO ANSWER)
        $this->cdr('L.217', 'Local/2002@from-queue-1;2', 'Local/2001@from-internal-xfer-2;1', 'FAILED', 45);
        $this->cdr('L.217', 'Local/2001@from-internal-xfer-2;2', 'PJSIP/2001-3', 'NO ANSWER');
        // Chuyển thành công
        $this->cdr('L.193', 'Local/2000@from-internal-xfer-3;2', 'PJSIP/2000-4', 'ANSWERED', 24);

        $this->assertSame(CallFlowService::TRANSFER_OUTCOME_NOT_ANSWERED, CallFlowService::blindTransferTargetOutcome('L.217', '2001'));
        $this->assertSame(CallFlowService::TRANSFER_OUTCOME_ANSWERED, CallFlowService::blindTransferTargetOutcome('L.193', '2000'));
    }

    private function cdr(string $linkedId, string $channel, string $dstChannel, string $disposition, int $billsec = 0): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            'linkedid' => $linkedId, 'channel' => $channel, 'dstchannel' => $dstChannel, 'disposition' => $disposition, 'billsec' => $billsec,
        ]);
    }
}
