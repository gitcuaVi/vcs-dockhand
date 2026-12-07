<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiAuthConfig;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Biểu đồ Nhân sự: khoảng ngày sai / quá dài bị từ chối trước khi truy vấn CDR.
 */
final class WorkforceTimelineRangeTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_supervisor');
        Schema::create('freshdesk_groups', function (Blueprint $t): void {
            $t->id();
            $t->string('group_id');
            $t->string('group_name')->nullable();
            $t->text('agent_ids')->nullable();
            $t->string('status')->nullable();
        });
    }

    #[Test]
    public function unknown_group_returns_no_agent_data(): void
    {
        $res = $this->postJson('/api/v1/calls/workforce-timeline', [
            'start_date' => '2026-11-28 00:00:00', 'end_date' => '2026-11-28 23:59:59', 'group_id' => 'khong-ton-tai',
        ], $this->headers());

        $this->assertSame(200, $res->status(), (string) $res->getContent());
        $this->assertSame([], $res->json('data.agents'));
    }

    /**
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function invalidRanges(): array
    {
        return [
            'không phải ngày' => ['abc', '2026-11-28 23:59:59'],
            'ngày không có thật' => ['2026-02-30 00:00:00', '2026-03-01 23:59:59'],
            'kết thúc trước bắt đầu' => ['2026-11-28 00:00:00', '2026-11-27 23:59:59'],
            'quá 31 ngày' => ['2026-10-01 00:00:00', '2026-11-28 23:59:59'],
            'quá dài' => ['0001-01-01 00:00:00', '2999-12-31 23:59:59'],
            'mảng thay vì chuỗi' => [['2026-11-28'], '2026-11-28 23:59:59'],
        ];
    }

    #[Test]
    #[DataProvider('invalidRanges')]
    public function invalid_range_is_rejected(mixed $start, mixed $end): void
    {
        $this->postJson('/api/v1/calls/workforce-timeline', ['start_date' => $start, 'end_date' => $end, 'granularity' => 'daily'], $this->headers())
            ->assertStatus(400)
            ->assertJsonPath('code', 400);
    }

    #[Test]
    public function thirty_days_range_used_by_app_is_accepted(): void
    {
        // App gửi 30 ngày gần nhất (hôm nay - 29 ngày .. hôm nay)
        $res = $this->postJson('/api/v1/calls/workforce-timeline', [
            'start_date' => '2026-10-30 00:00:00', 'end_date' => '2026-11-28 23:59:59', 'granularity' => 'daily',
        ], $this->headers());

        $this->assertSame(200, $res->status(), (string) $res->getContent());
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        $token = CtiAuthConfig::tokenService()
            ->issueAccess(['sub' => 1, 'gid' => 1, 'em' => 'agent@example.test', 'uid' => '1001', 'role' => 'cti_supervisor'])['access_token'];

        return ['Authorization' => 'Bearer '.$token];
    }
}
