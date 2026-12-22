<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\MissedCallTenantResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

/**
 * Finding N4: tenant của cuộc nhỡ suy ra từ hàng đợi (group_hotline.queues) hoặc số hotline (group_hotline.hotline_number).
 */
final class MissedCallTenantResolverTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        $this->seedTenantAndAgent('cti_admin');
        Schema::create('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->string('status')->nullable();
            $t->text('queues')->nullable();
            $t->text('hotline_number')->nullable();
        });
    }

    private function hotline(int $groupId, string $queues, string $status = 'publish', ?string $hotline = null): void
    {
        DB::table('group_hotline')->insert(['groupId' => $groupId, 'status' => $status, 'queues' => $queues, 'hotline_number' => $hotline]);
    }

    #[Test]
    public function single_published_tenant_is_used_without_matching_the_queue(): void
    {
        $this->hotline(1, '20000');

        $this->assertSame(1, MissedCallTenantResolver::resolve('20000'));
        $this->assertSame(1, MissedCallTenantResolver::resolve('bat-ky'), 'Một tenant thì không cần so khớp hàng đợi');
    }

    #[Test]
    public function without_any_published_queue_only_a_single_tenant_system_is_resolved(): void
    {
        $this->assertNull(MissedCallTenantResolver::resolve('20000'), 'Có 2 tenant thì không lấy tạm tenant đầu tiên');

        DB::table('groups')->where('id', 1)->delete();

        $this->assertSame(2, MissedCallTenantResolver::resolve('20000'));
    }

    #[Test]
    public function a_system_without_any_tenant_resolves_nothing(): void
    {
        DB::table('groups')->delete();

        $this->assertNull(MissedCallTenantResolver::resolve('20000'));
        $this->assertNull(MissedCallTenantResolver::onlyTenant());
    }

    #[Test]
    public function with_several_tenants_the_queue_must_match_exactly_one(): void
    {
        $this->hotline(1, '20000,20001');
        $this->hotline(2, '30000');

        $this->assertSame(1, MissedCallTenantResolver::resolve('20001'));
        $this->assertSame(2, MissedCallTenantResolver::resolve('30000'));
        $this->assertNull(MissedCallTenantResolver::resolve('99999'));
        $this->assertNull(MissedCallTenantResolver::resolve(''));
    }

    #[Test]
    public function hotline_number_stored_as_json_also_identifies_the_tenant(): void
    {
        $this->hotline(1, '20000', 'publish', '["02873000593"]');
        $this->hotline(2, '30000', 'publish', '["19006720"]');

        $this->assertSame(2, MissedCallTenantResolver::resolve('19006720'));
    }

    #[Test]
    public function queue_owned_by_two_tenants_is_ambiguous(): void
    {
        $this->hotline(1, '20000');
        $this->hotline(2, '20000');

        $this->assertNull(MissedCallTenantResolver::resolve('20000'));
    }

    #[Test]
    public function unpublished_or_empty_rows_do_not_count_as_tenants(): void
    {
        $this->hotline(1, '20000');
        $this->hotline(2, '30000', 'draft');
        $this->hotline(3, '', 'publish');

        $this->assertSame([1], MissedCallTenantResolver::publishedTenantIds());
    }
}
