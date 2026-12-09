<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\BuildsMissedCallFixture;
use Tests\TestCase;

/**
 * Gỡ Ticket ở tab Lịch sử: dòng hiển thị Ticket qua các chặng cùng phiên gọi (getTicketMap), nên gỡ cũng phải tìm liên kết
 * như vậy. Mã trên dòng (chặng đã nghe) có thể khác mã đã lưu khi gán ở Wrap-up (chặng đầu của phiên).
 */
final class UnlinkTicketSessionLookupTest extends TestCase
{
    use BuildsMissedCallFixture;
    use RefreshDatabase;

    private const FIRST_LEG = '1796820481.13';

    private const ANSWERED_LEG = '1796820501.14';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMissedCallFixture();
        $this->callSession(self::FIRST_LEG, self::ANSWERED_LEG, '2000');
    }

    /** Phiên gọi: chặng đầu (vào hàng đợi) và chặng đã nghe của một máy nhánh */
    private function callSession(string $firstLeg, string $answeredLeg, string $agentExtension): void
    {
        DB::connection('asteriskcdrdb')->table('cdr')->insert([
            ['uniqueid' => $firstLeg, 'linkedid' => $firstLeg, 'src' => self::PHONE, 'dst' => '20000', 'dstchannel' => '',
                'disposition' => 'ANSWERED', 'billsec' => 0, 'calldate' => '2026-12-09 19:48:01'],
            ['uniqueid' => $answeredLeg, 'linkedid' => $firstLeg, 'src' => self::PHONE, 'dst' => $agentExtension, 'dstchannel' => 'PJSIP/'.$agentExtension.'-0001',
                'disposition' => 'ANSWERED', 'billsec' => 15, 'calldate' => '2026-12-09 19:48:21'],
        ]);
    }

    private function association(string $callId, string $ticketId = '20272', array $extra = []): void
    {
        DB::table('call_ticket_associations')->insert($extra + [
            'tenant_id' => 1, 'call_uniqueid' => $callId, 'ticket_id' => $ticketId, 'ticket_subject' => 'Ho tro',
            'customer_phone' => self::PHONE, 'agent_extension' => '2000', 'status' => 'assigned', 'is_missed_call' => 0,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $role = 'cti_admin'): array
    {
        $identity = ['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => $role];

        return ['Authorization' => 'Bearer '.CtiAuthConfig::tokenService()->issueAccess($identity)['access_token']];
    }

    private function ticketOf(string $callId): ?string
    {
        $value = DB::table('call_ticket_associations')->where('call_uniqueid', $callId)->value('ticket_id');

        return $value === null ? null : (string) $value;
    }

    #[Test]
    public function unlink_from_answered_leg_row_unlinks_the_association_stored_under_the_first_leg(): void
    {
        $this->association(self::FIRST_LEG);

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => self::ANSWERED_LEG], $this->headers())->assertOk();

        $record = DB::table('call_ticket_associations')->where('call_uniqueid', self::FIRST_LEG)->first();
        $this->assertNull($record->ticket_id);
        $this->assertSame('unlinked', $record->status);
        $this->assertSame('20272', $record->previous_ticket_id);
        $this->assertSame(1, DB::table('call_ticket_associations')->count(), 'Không tạo thêm liên kết nào');
    }

    #[Test]
    public function unlink_by_the_stored_id_still_works_as_before(): void
    {
        $this->association(self::FIRST_LEG);

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => self::FIRST_LEG], $this->headers())->assertOk();

        $this->assertNull($this->ticketOf(self::FIRST_LEG));
    }

    #[Test]
    public function exact_match_wins_over_other_associations_in_the_session(): void
    {
        $this->association(self::FIRST_LEG, '20272');
        $this->association(self::ANSWERED_LEG, '20300', ['agent_extension' => '2000']);

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => self::ANSWERED_LEG], $this->headers())->assertOk();

        $this->assertNull($this->ticketOf(self::ANSWERED_LEG));
        $this->assertSame('20272', $this->ticketOf(self::FIRST_LEG), 'Liên kết khác trong phiên không bị đụng');
    }

    #[Test]
    public function several_candidate_associations_in_the_session_are_not_guessed(): void
    {
        $this->association(self::FIRST_LEG, '20272');
        $this->association('1796820510.15', '20300');
        DB::connection('asteriskcdrdb')->table('cdr')->insert(['uniqueid' => '1796820510.15', 'linkedid' => self::FIRST_LEG, 'src' => '2000',
            'dst' => '2001', 'dstchannel' => 'PJSIP/2001-0002', 'disposition' => 'ANSWERED', 'billsec' => 10, 'calldate' => '2026-12-09 19:48:30']);

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => self::ANSWERED_LEG], $this->headers())->assertStatus(406);

        $this->assertSame('20272', $this->ticketOf(self::FIRST_LEG));
        $this->assertSame('20300', $this->ticketOf('1796820510.15'));
    }

    #[Test]
    public function automatic_missed_call_ticket_in_the_session_is_not_unlinked_from_an_answered_row(): void
    {
        $this->association(self::FIRST_LEG, '20264', ['is_missed_call' => 1, 'status' => 'unassigned']);

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => self::ANSWERED_LEG], $this->headers())->assertStatus(406);

        $this->assertSame('20264', $this->ticketOf(self::FIRST_LEG));
    }

    #[Test]
    public function call_with_no_association_anywhere_in_the_session_still_returns_not_linked(): void
    {
        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => self::ANSWERED_LEG], $this->headers())->assertStatus(406);
    }

    #[Test]
    public function association_of_another_tenant_in_the_same_session_is_never_unlinked(): void
    {
        $this->association(self::FIRST_LEG, '20272', ['tenant_id' => 2]);

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => self::ANSWERED_LEG], $this->headers())->assertStatus(406);

        $this->assertSame('20272', $this->ticketOf(self::FIRST_LEG));
    }

    #[Test]
    public function agent_can_unlink_from_row_of_a_session_that_includes_their_own_extension(): void
    {
        $this->association(self::FIRST_LEG);

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => self::ANSWERED_LEG], $this->headers('cti_agent'))->assertOk();

        $this->assertNull($this->ticketOf(self::FIRST_LEG));
    }

    #[Test]
    public function agent_cannot_unlink_a_session_that_does_not_include_their_extension(): void
    {
        $other = ['1796820600.20', '1796820620.21'];
        $this->callSession($other[0], $other[1], '2001');
        $this->association($other[0], '20400', ['agent_extension' => '2001']);

        $this->postJson('/api/v1/calls/unlink-ticket', ['call_uniqueid' => $other[1]], $this->headers('cti_agent'))
            ->assertStatus(404)
            ->assertJsonPath('status', 'call_not_found');

        $this->assertSame('20400', $this->ticketOf($other[0]));
    }
}
