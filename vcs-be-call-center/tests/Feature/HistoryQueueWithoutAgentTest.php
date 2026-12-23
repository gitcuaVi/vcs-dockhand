<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\HistoryEndpointFixture;
use Tests\Support\WritesQueueLog;
use Tests\TestCase;

/**
 * Lịch sử cuộc gọi khi tổng đài tự nhấc máy (hàng đợi, bản ghi âm, IVR) mà không Agent nào nghe:
 * - đã tới hàng đợi: cuộc nhỡ của hàng đợi, kể cả khi CDR chỉ còn chặng phát bản ghi âm (cuộc thật UAT 23/12/2026 16:22)
 * - khách cúp trong IVR / thông báo ghi âm (DEV-02): không hiện
 */
final class HistoryQueueWithoutAgentTest extends TestCase
{
    use HistoryEndpointFixture;
    use RefreshDatabase;
    use WritesQueueLog;

    private const QUEUE = '5000';

    private const AT = '2026-12-04 16:22:58';

    private const TRUNK = 'PJSIP/FPT_MobiTrunk-0000001f';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHistoryFixture();
    }

    private function recordingLeg(string $callId): void
    {
        $this->cdr($callId, $callId, '0901234567', '12', 'Hangup', 'ANSWERED', self::AT, 149, self::TRUNK, '');
    }

    /** @param array<string, mixed> $data */
    private function assertOnlyQueueMissedCall(array $data): void
    {
        $this->assertCount(1, $data['calls']);
        $call = $data['calls'][0];
        $this->assertTrue($call['is_missed']);
        $this->assertSame('0901234567', $call['customer_phone']);
        $this->assertSame(self::QUEUE, $call['queue_number']);
        $this->assertSame('', $call['agent_extension']);
        $this->assertSame(1, $data['summary']['missed_calls']);
        $this->assertSame(0, $data['summary']['connected_calls']);
    }

    #[Test]
    public function timeout_then_recording_is_listed_as_missed_call_of_the_queue(): void
    {
        $this->recordingLeg('Q1');
        $this->queueEvents('Q1', self::QUEUE, ['DID', 'ENTERQUEUE', 'EXITWITHTIMEOUT'], self::AT);

        $this->assertOnlyQueueMissedCall($this->history(['2000', '2001']));
        $this->assertOnlyQueueMissedCall($this->history([]));
    }

    #[Test]
    public function agent_phone_rang_then_recording_is_missed_with_and_without_extension_list(): void
    {
        $this->cdr('Q2', 'Q2.1', '0901234567', '2000', 'Dial', 'NO ANSWER', self::AT, 0, 'Local/2000@from-queue-00000011;2', 'PJSIP/2000-0000a1');
        $this->cdr('Q2', 'Q2', '0901234567', self::QUEUE, 'Queue', 'NO ANSWER', self::AT, 120, self::TRUNK, 'Local/2000@from-queue-00000011;1');
        $this->recordingLeg('Q2');
        $this->queueEvents('Q2', self::QUEUE, ['DID', 'ENTERQUEUE', 'RINGNOANSWER', 'EXITWITHTIMEOUT'], self::AT);

        $this->assertOnlyQueueMissedCall($this->history(['2000', '2001']));
        $this->assertOnlyQueueMissedCall($this->history([]));
    }

    #[Test]
    public function customer_hanging_up_before_the_queue_is_never_listed(): void
    {
        $this->cdr('I1', 'I1', '0901234567', 's', 'BackGround', 'ANSWERED', self::AT, 5, self::TRUNK, '');
        $this->cdr('I2', 'I2', '0901234568', self::QUEUE, 'Playback', 'ANSWERED', self::AT, 5, self::TRUNK, '');

        foreach ([['2000', '2001'], []] as $extensions) {
            $data = $this->history($extensions);
            $this->assertCount(0, $data['calls']);
            $this->assertSame(0, $data['summary']['connected_calls']);
        }
    }

    #[Test]
    public function queue_of_another_tenant_is_not_listed(): void
    {
        $this->recordingLeg('Q3');
        $this->queueEvents('Q3', '7777', ['DID', 'ENTERQUEUE', 'EXITWITHTIMEOUT'], self::AT);

        $this->assertCount(0, $this->history(['2000', '2001'])['calls']);
    }

    #[Test]
    public function agent_limited_to_own_extension_does_not_see_the_queue_call(): void
    {
        $this->recordingLeg('Q4');
        $this->queueEvents('Q4', self::QUEUE, ['DID', 'ENTERQUEUE', 'EXITWITHTIMEOUT'], self::AT);

        $this->assertCount(0, $this->history(['2000'])['calls']);
    }

    #[Test]
    public function call_answered_by_an_agent_stays_connected_without_extension_list(): void
    {
        $this->cdr('A1', 'A1.1', '0901234567', '2000', 'Dial', 'ANSWERED', self::AT, 40, 'Local/2000@from-queue-00000011;2', 'PJSIP/2000-0000a1');
        $this->cdr('A1', 'A1', '0901234567', self::QUEUE, 'Queue', 'ANSWERED', self::AT, 50, self::TRUNK, 'Local/2000@from-queue-00000011;1');
        $this->cdr('A1', 'A1', '0901234567', 's', 'Playback', 'ANSWERED', self::AT, 5, self::TRUNK, '');
        $this->queueEvents('A1', self::QUEUE, ['DID', 'ENTERQUEUE', 'CONNECT', 'COMPLETEAGENT'], self::AT);

        $data = $this->history([]);

        $this->assertCount(1, $data['calls']);
        $this->assertFalse($data['calls'][0]['is_missed']);
        $this->assertSame('2000', $data['calls'][0]['agent_extension']);
    }
}
