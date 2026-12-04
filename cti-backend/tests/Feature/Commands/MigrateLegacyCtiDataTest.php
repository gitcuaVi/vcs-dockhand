<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesMitekTables;
use Tests\TestCase;

final class MigrateLegacyCtiDataTest extends TestCase
{
    use CreatesMitekTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMitekTables();
        Schema::table('freshdesk_config', fn (Blueprint $t) => $t->string('role_code', 50)->nullable());
        Schema::create('cti_aux_reason_labels', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedBigInteger('tenant_id');
            $t->string('reason_code', 64);
            $t->string('display_name', 128);
        });

        DB::table('freshdesk_config')->insert([
            ['fd_userId' => '1001', 'fd_email' => 'a@x', 'groupId' => 1, 'role_code' => 'cti_admin'],
            ['fd_userId' => '1002', 'fd_email' => 'b@x', 'groupId' => 1, 'role_code' => null],
        ]);
        DB::table('reason_list')->insert([
            ['reason_name' => 'Lunch', 'reason_enabled' => 1, 'groupId' => 1],
            ['reason_name' => 'WC', 'reason_enabled' => 0, 'groupId' => 1],
            ['reason_name' => 'LUNCH', 'reason_enabled' => 0, 'groupId' => 1],
            ['reason_name' => 'KHAC_TENANT', 'reason_enabled' => 1, 'groupId' => 9],
        ]);
        DB::table('cti_aux_reason_labels')->insert(['tenant_id' => 1, 'reason_code' => 'LUNCH', 'display_name' => 'Ăn trưa']);
    }

    #[Test]
    public function dry_run_writes_nothing(): void
    {
        $this->artisan('cti:migrate-legacy-data --dry-run')->assertSuccessful();

        $this->assertDatabaseCount('cti_user_roles', 0);
        $this->assertDatabaseCount('cti_aux_reasons', 0);
    }

    #[Test]
    public function copies_roles_and_reasons_with_labels_once(): void
    {
        $this->artisan('cti:migrate-legacy-data')->assertSuccessful();
        $this->artisan('cti:migrate-legacy-data')->assertSuccessful();

        $this->assertDatabaseCount('cti_user_roles', 1);
        $this->assertDatabaseHas('cti_user_roles', ['tenant_id' => 1, 'fd_user_id' => '1001', 'role_code' => 'cti_admin']);

        $reasons = DB::table('cti_aux_reasons')->orderBy('sort_order')->get();
        $this->assertSame(['LUNCH', 'WC'], $reasons->pluck('reason_code')->all(), 'Mã viết hoa, trùng mã lấy dòng đầu, chỉ tenant có Agent');
        $this->assertSame('Ăn trưa', $reasons[0]->display_name);
        $this->assertSame(1, (int) $reasons[0]->enabled);
        $this->assertNull($reasons[1]->display_name);
        $this->assertSame(0, (int) $reasons[1]->enabled);
    }

    #[Test]
    public function edits_made_after_migration_are_not_overwritten(): void
    {
        $this->artisan('cti:migrate-legacy-data')->assertSuccessful();
        DB::table('cti_user_roles')->update(['role_code' => 'cti_supervisor']);

        $this->artisan('cti:migrate-legacy-data')->assertSuccessful();

        $this->assertDatabaseHas('cti_user_roles', ['fd_user_id' => '1001', 'role_code' => 'cti_supervisor']);
    }
}
