<?php

declare(strict_types=1);

namespace Tests\Feature\Mitek;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Migration nới customer_blacklist.phone và customer_blacklist.reason: số quốc tế dài và lý do dài không còn bị cắt khi lưu.
 * SQLite không áp độ dài cột, nên ở đây kiểm kiểu cột, dữ liệu cũ và ràng buộc; độ dài thật kiểm trên MariaDB.
 */
final class WidenCustomerBlacklistMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'customer_blacklist';

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_26_000001_widen_customer_blacklist_phone_and_reason.php');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTable('varchar(12)', 'varchar(100)');
        DB::table(self::TABLE)->insert(['phone' => '0912345678', 'groupId' => 1, 'calltype' => 'in', 'reason' => 'Spam']);
    }

    private function createTable(string $phoneType, string $reasonType): void
    {
        Schema::dropIfExists(self::TABLE);
        DB::statement('CREATE TABLE '.self::TABLE." (id integer primary key autoincrement, phone {$phoneType} not null, groupId integer not null, calltype varchar(50) not null, reason {$reasonType} null)");
        DB::statement('CREATE UNIQUE INDEX uniq_phone_group_type ON '.self::TABLE.' (phone, groupId, calltype)');
    }

    /**
     * @return array<string, mixed>
     */
    private function column(string $name): array
    {
        return collect(Schema::getColumns(self::TABLE))->firstWhere('name', $name);
    }

    #[Test]
    public function up_widens_both_columns_and_keeps_rows_and_nullability(): void
    {
        $this->migration()->up();

        $this->assertNotSame('varchar(12)', $this->column('phone')['type']);
        $this->assertNotSame('varchar(100)', $this->column('reason')['type']);
        $this->assertFalse($this->column('phone')['nullable']);
        $this->assertTrue($this->column('reason')['nullable']);
        $this->assertDatabaseHas(self::TABLE, ['phone' => '0912345678', 'groupId' => 1, 'calltype' => 'in', 'reason' => 'Spam']);
    }

    #[Test]
    public function up_keeps_the_unique_key(): void
    {
        $this->migration()->up();

        $unique = collect(Schema::getIndexes(self::TABLE))->filter(static fn (array $index): bool => $index['unique'] && ! $index['primary']);
        $this->assertSame([['phone', 'groupId', 'calltype']], $unique->pluck('columns')->values()->all());
    }

    #[Test]
    public function up_can_run_twice(): void
    {
        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(1, DB::table(self::TABLE)->count());
    }

    #[Test]
    public function up_never_narrows_a_wider_column(): void
    {
        $this->createTable('varchar(64)', 'text');

        $this->migration()->up();

        $this->assertSame('varchar(64)', $this->column('phone')['type']);
        $this->assertSame('text', $this->column('reason')['type']);
    }

    #[Test]
    public function up_does_nothing_when_the_table_does_not_exist(): void
    {
        Schema::drop(self::TABLE);

        $this->migration()->up();

        $this->assertFalse(Schema::hasTable(self::TABLE));
    }

    #[Test]
    public function down_keeps_the_wide_columns_so_no_data_is_cut(): void
    {
        $this->migration()->up();
        $long = '086123456789012';
        DB::table(self::TABLE)->insert(['phone' => $long, 'groupId' => 1, 'calltype' => 'in', 'reason' => str_repeat('a', 255)]);

        $this->migration()->down();

        $this->assertDatabaseHas(self::TABLE, ['phone' => $long, 'reason' => str_repeat('a', 255)]);
        $this->assertNotSame('varchar(12)', $this->column('phone')['type']);
    }
}
