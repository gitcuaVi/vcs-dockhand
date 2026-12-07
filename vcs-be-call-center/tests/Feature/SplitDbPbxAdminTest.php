<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Group;
use App\Services\MitekNative\SharedTables;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;

/**
 * Chạy lại toàn bộ PbxAdminTest khi cti-backend dùng DB riêng:
 * `groups`, `group_hotline` (micti đọc chung) nằm ở kết nối dùng chung, mọi bảng khác ở kết nối mặc định.
 */
final class SplitDbPbxAdminTest extends PbxAdminTest
{
    private const SHARED = 'shared_test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.'.self::SHARED => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $this->moveToShared('groups', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('secret')->nullable();
            $t->string('connector_server')->nullable();
            $t->text('config')->nullable();
        });
        $this->moveToShared('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('extensions')->nullable();
            $t->string('queues')->nullable();
            $t->text('fixed_number')->nullable();
            $t->string('hotline_number')->nullable();
            $t->string('status')->default('publish');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->integer('created_by')->default(0);
            $t->integer('updated_by')->default(0);
        });
        config(['database.shared_connection' => self::SHARED]);
    }

    #[Test]
    public function shared_tables_live_only_on_shared_connection(): void
    {
        $this->assertFalse(Schema::hasTable('groups'));
        $this->assertFalse(Schema::hasTable('group_hotline'));
        $this->assertSame(self::SHARED, (new Group)->getConnectionName());
        $this->assertSame('tenant-secret-1', Group::query()->where('id', 1)->value('secret'));
        $this->assertSame('2000,2001', SharedTables::table('group_hotline')->where('groupId', 1)->value('extensions'));
    }

    #[Test]
    public function transaction_rolls_back_both_connections(): void
    {
        try {
            SharedTables::transaction(function (): void {
                SharedTables::table('group_hotline')->where('groupId', 1)->update(['extensions' => '9999']);
                DB::table('data_history')->insert(['action' => 'update', 'action_type' => 'group_hotline']);
                throw new \RuntimeException('lỗi giữa chừng');
            });
            $this->fail('Phải ném lỗi');
        } catch (\RuntimeException) {
        }

        $this->assertSame('2000,2001', SharedTables::table('group_hotline')->where('groupId', 1)->value('extensions'));
        $this->assertSame(0, DB::table('data_history')->count());
    }

    private function moveToShared(string $table, \Closure $schema): void
    {
        $rows = DB::table($table)->get()->map(static fn (object $r): array => (array) $r)->all();
        Schema::connection(self::SHARED)->create($table, $schema);
        foreach ($rows as $row) {
            DB::connection(self::SHARED)->table($table)->insert(array_intersect_key(
                $row,
                array_flip(Schema::connection(self::SHARED)->getColumnListing($table))
            ));
        }
        Schema::drop($table);
    }
}
