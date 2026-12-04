<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dựng các bảng Mitek (và cti_roles đã có sẵn trên production) trong SQLite :memory: cho test.
 * Chỉ khai báo các cột backend mới dùng.
 */
trait CreatesMitekTables
{
    protected function createMitekTables(): void
    {
        Schema::create('groups', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('secret')->nullable();
            $table->string('connector_server')->nullable();
        });

        Schema::create('freshdesk_config', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('fd_userId', 200);
            $table->string('fd_email')->nullable();
            $table->string('fd_name')->nullable();
            $table->string('extension')->nullable();
            $table->unsignedInteger('groupId');
            $table->string('status')->nullable();
            $table->string('type')->nullable();
            $table->string('device')->nullable();
            $table->dateTime('updated_at')->nullable();
        });

        Schema::create('user_cti_logs', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('extension')->nullable();
            $table->string('fd_email')->nullable();
            $table->string('type')->nullable();
            $table->integer('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('reason_list', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('reason_name');
            $table->tinyInteger('reason_enabled')->default(1);
            $table->unsignedInteger('groupId');
        });

        Schema::create('cti_roles', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedBigInteger('tenant_id')->default(0);
            $table->string('role_code', 50);
            $table->unique(['tenant_id', 'role_code']);
            $table->string('role_name')->nullable();
            $table->text('description')->nullable();
            $table->text('permissions')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Bảng tối thiểu để cti-auth/login tự dựng dữ liệu Agent (hàng đợi, máy nhánh WebRTC, số gọi ra).
     */
    protected function createLoginTables(): void
    {
        Schema::create('group_hotline', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('extensions')->nullable();
            $t->text('queues')->nullable();
            $t->text('queue_config')->nullable();
        });
        Schema::create('group_config', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('groupId');
            $t->text('list_extension_webrtc')->nullable();
            $t->text('list_extension_softphone')->nullable();
        });
        Schema::create('group_context_did', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('did');
            $t->string('type');
            $t->string('status');
        });
        DB::table('group_hotline')->insert(['groupId' => 1, 'extensions' => '2000,2001', 'queues' => '5000', 'queue_config' => '{}']);
        DB::table('group_config')->insert(['groupId' => 1, 'list_extension_webrtc' => '["2001"]']);
    }

    protected function seedTenantAndAgent(string $role = 'cti_agent', string $status = 'active'): int
    {
        DB::table('groups')->insert(['id' => 1, 'secret' => 'tenant-secret-1', 'connector_server' => 'Voice_server_1']);
        DB::table('groups')->insert(['id' => 2, 'secret' => 'tenant-secret-2', 'connector_server' => 'Voice_server_1']);

        $configId = DB::table('freshdesk_config')->insertGetId([
            'fd_userId' => '1001',
            'fd_email' => 'agent@example.test',
            'fd_name' => 'Agent A',
            'extension' => '2000',
            'groupId' => 1,
            'status' => $status,
            'type' => 'hotdesk',
            'device' => 'webrtc',
        ]);

        DB::table('cti_user_roles')->insert([
            'tenant_id' => 1,
            'fd_user_id' => '1001',
            'role_code' => $role,
        ]);

        return $configId;
    }
}
