<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CtiAuth\CtiPermissions;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

final class DatabaseSeederTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        DB::table('groups')->insert([['id' => 1, 'secret' => 's1'], ['id' => 2, 'secret' => 's2']]);
    }

    #[Test]
    public function seeds_default_roles_and_reasons_for_every_tenant(): void
    {
        $this->seed(DatabaseSeeder::class);

        $roles = DB::table('cti_roles')->pluck('permissions', 'role_code');
        $this->assertSame(['cti_admin', 'cti_supervisor', 'cti_agent'], $roles->keys()->all());
        foreach (CtiPermissions::DEFAULTS as $code => $permissions) {
            $this->assertSame($permissions, json_decode($roles[$code], true));
        }
        // Finding T11 / T2: môi trường mới có sẵn quyền Agent xem lịch sử của mình và quyền chặn số của Admin, Supervisor
        $this->assertContains('history.view_own', json_decode($roles['cti_agent'], true));
        $this->assertNotContains('tab.history', json_decode($roles['cti_agent'], true));
        $this->assertContains('blacklist.manage', json_decode($roles['cti_supervisor'], true));
        foreach ([1, 2] as $tenantId) {
            $reasons = DB::table('cti_aux_reasons')->where('tenant_id', $tenantId)->orderBy('sort_order')->get();
            $this->assertSame(['LUNCH', 'WC', 'MEETING', 'TRAINING', 'ACW', 'OTHER'], $reasons->pluck('reason_code')->all());
            $this->assertSame('Ăn trưa', $reasons[0]->display_name);
            $this->assertSame([1, 2, 3, 4, 5, 6], $reasons->pluck('sort_order')->map(static fn ($o): int => (int) $o)->all());
        }
    }

    #[Test]
    public function rerun_keeps_admin_changes_and_existing_reasons(): void
    {
        DB::table('cti_roles')->insert(['role_code' => 'cti_agent', 'role_name' => 'Agent', 'permissions' => '["app.cti_softphone"]']);
        DB::table('cti_aux_reasons')->insert(['tenant_id' => 2, 'reason_code' => 'BREAK', 'display_name' => 'Nghỉ giải lao', 'enabled' => true, 'sort_order' => 1]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(3, DB::table('cti_roles')->count());
        $this->assertSame('["app.cti_softphone"]', DB::table('cti_roles')->where('role_code', 'cti_agent')->value('permissions'));
        $this->assertSame(6, DB::table('cti_aux_reasons')->where('tenant_id', 1)->count());
        $this->assertSame(['BREAK'], DB::table('cti_aux_reasons')->where('tenant_id', 2)->pluck('reason_code')->all());
    }
}
