<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Finding A4 (review DH01 vòng 2): UNIQUE (call_uniqueid) toàn cục -> UNIQUE (tenant_id, call_uniqueid).
 */
final class CallAssociationUniquePerTenantMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'call_ticket_associations';

    private function migration(): Migration
    {
        return require base_path('database/migrations/2026_12_10_000001_make_call_ticket_association_unique_per_tenant.php');
    }

    /** Bảng ở dạng trước khi đổi: UNIQUE (call_uniqueid) toàn cục */
    private function createLegacyTable(): void
    {
        Schema::create(self::TABLE, function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(0);
            $t->string('call_uniqueid', 64)->unique('uniq_call');
            $t->string('ticket_id')->nullable();
        });
    }

    private function insertRow(int $tenantId, string $callId, string $ticketId = '1'): void
    {
        DB::table(self::TABLE)->insert(['tenant_id' => $tenantId, 'call_uniqueid' => $callId, 'ticket_id' => $ticketId]);
    }

    /**
     * @return array<int, array<int, string>> cột của từng chỉ mục duy nhất (không tính khoá chính)
     */
    private function uniqueIndexColumns(): array
    {
        return array_values(array_map(
            static fn (array $index): array => $index['columns'],
            array_filter(Schema::getIndexes(self::TABLE), static fn (array $index): bool => $index['unique'] && ! $index['primary'])
        ));
    }

    #[Test]
    public function before_the_change_another_tenant_cannot_use_the_same_call_id(): void
    {
        $this->createLegacyTable();
        $this->insertRow(1, '1796820481.13');

        $this->expectException(QueryException::class);
        $this->insertRow(2, '1796820481.13');
    }

    #[Test]
    public function after_up_two_tenants_can_have_the_same_call_id(): void
    {
        $this->createLegacyTable();
        $this->insertRow(1, '1796820481.13');

        $this->migration()->up();

        $this->insertRow(2, '1796820481.13', '2');
        $this->assertSame(2, DB::table(self::TABLE)->where('call_uniqueid', '1796820481.13')->count());
        $this->assertSame([['tenant_id', 'call_uniqueid']], $this->uniqueIndexColumns(), 'Chỉ còn ràng buộc theo tenant');
    }

    #[Test]
    public function after_up_the_same_tenant_still_cannot_duplicate_a_call_id(): void
    {
        $this->createLegacyTable();
        $this->migration()->up();
        $this->insertRow(1, '1796820481.13');

        $this->expectException(QueryException::class);
        $this->insertRow(1, '1796820481.13');
    }

    #[Test]
    public function up_keeps_existing_rows_untouched(): void
    {
        $this->createLegacyTable();
        $this->insertRow(1, '111.1', '10');
        $this->insertRow(1, '222.2', '20');

        $this->migration()->up();

        $this->assertSame(['10', '20'], DB::table(self::TABLE)->orderBy('id')->pluck('ticket_id')->map(static fn ($v): string => (string) $v)->all());
    }

    #[Test]
    public function up_is_safe_to_run_twice(): void
    {
        $this->createLegacyTable();

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame([['tenant_id', 'call_uniqueid']], $this->uniqueIndexColumns());
    }

    #[Test]
    public function up_does_nothing_when_the_table_does_not_exist(): void
    {
        $this->migration()->up();

        $this->assertFalse(Schema::hasTable(self::TABLE));
    }

    #[Test]
    public function up_refuses_when_pairs_are_already_duplicated(): void
    {
        Schema::create(self::TABLE, function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(0);
            $t->string('call_uniqueid', 64);
            $t->string('ticket_id')->nullable();
        });
        $this->insertRow(1, '111.1');
        $this->insertRow(1, '111.1');

        $this->expectException(RuntimeException::class);
        $this->migration()->up();
    }

    #[Test]
    public function down_restores_the_global_constraint_when_no_call_id_is_shared(): void
    {
        $this->createLegacyTable();
        $this->migration()->up();
        $this->insertRow(1, '111.1');
        $this->insertRow(2, '222.2');

        $this->migration()->down();

        $this->assertSame([['call_uniqueid']], $this->uniqueIndexColumns());
    }

    #[Test]
    public function down_keeps_the_tenant_constraint_when_a_call_id_is_shared_between_tenants(): void
    {
        $this->createLegacyTable();
        $this->migration()->up();
        $this->insertRow(1, '111.1');
        $this->insertRow(2, '111.1');

        $this->migration()->down();

        $this->assertSame([['tenant_id', 'call_uniqueid']], $this->uniqueIndexColumns(), 'Không làm hỏng rollback khi có dữ liệu trùng mã');
        $this->assertSame(2, DB::table(self::TABLE)->count());
    }
}
