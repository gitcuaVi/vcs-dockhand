<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bản sao gọn dữ liệu Freshdesk để tra khách + Ticket đang mở không tốn API mỗi cuộc gọi
 * (hạn mức Freshdesk tính cho cả tài khoản; khách có hàng nghìn Ticket đọc lại mỗi lần sẽ quá thời gian chờ).
 * Freshdesk vẫn là nguồn gốc: xóa trắng 3 bảng thì đồng bộ nạp lại, không mất dữ liệu thật. Xem ADR-0020.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cti_fd_open_tickets')) {
            Schema::create('cti_fd_open_tickets', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->comment('groups.id của Mitek');
                $table->unsignedBigInteger('ticket_id')->comment('Mã Ticket Freshdesk');
                $table->unsignedBigInteger('requester_id')->comment('Contact Freshdesk của khách');
                $table->string('subject', 255)->default('');
                $table->unsignedSmallInteger('status')->comment('Chỉ trạng thái đang mở; Resolved 4 / Closed 5 bị xóa dòng');
                $table->unsignedTinyInteger('priority')->nullable();
                $table->unsignedTinyInteger('source')->nullable();
                $table->string('type', 100)->nullable();
                $table->unsignedBigInteger('group_id')->nullable();
                $table->unsignedBigInteger('responder_id')->nullable();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->dateTime('due_by')->nullable()->comment('UTC');
                $table->dateTime('fd_created_at')->nullable()->comment('UTC');
                $table->dateTime('fd_updated_at')->nullable()->comment('UTC');
                $table->dateTime('synced_at')->nullable()->comment('UTC, lần ghi gần nhất');

                $table->unique(['tenant_id', 'ticket_id'], 'uq_cti_fd_open_tickets_ticket');
                $table->index(['tenant_id', 'requester_id', 'fd_created_at'], 'ix_cti_fd_open_tickets_requester');
                $table->index(['tenant_id', 'fd_updated_at'], 'ix_cti_fd_open_tickets_updated');
            });
        }

        if (! Schema::hasTable('cti_fd_contact_phones')) {
            Schema::create('cti_fd_contact_phones', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->unsignedBigInteger('contact_id')->comment('Contact Freshdesk');
                $table->string('phone_key', 20)->comment('Số chỉ chữ số, 84xxx đổi về 0xxx');
                $table->string('phone_source', 10)->comment('phone | mobile | other');
                $table->string('contact_name', 255)->default('');
                $table->dateTime('fd_updated_at')->nullable()->comment('UTC');
                $table->dateTime('synced_at')->nullable()->comment('UTC');

                $table->unique(['tenant_id', 'contact_id', 'phone_key'], 'uq_cti_fd_contact_phones');
                $table->index(['tenant_id', 'phone_key'], 'ix_cti_fd_contact_phones_key');
            });
        }

        if (! Schema::hasTable('cti_fd_sync_state')) {
            Schema::create('cti_fd_sync_state', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id');
                $table->string('scope', 64)->comment('tickets | tickets_deleted | tickets_spam | contacts | preload | requester:<id>');
                $table->dateTime('cursor_updated_at')->nullable()->comment('UTC, mốc updated_at đã xử lý tới');
                $table->unsignedBigInteger('cursor_id')->nullable();
                $table->unsignedInteger('next_page')->nullable()->comment('Trang tiếp theo khi đang nạp dần');
                $table->string('status', 16)->default('idle')->comment('idle | running | done | partial | error');
                $table->dateTime('last_run_at')->nullable();
                $table->dateTime('last_success_at')->nullable();
                $table->text('last_error')->nullable();
                $table->unsignedInteger('items_synced')->default(0);

                $table->unique(['tenant_id', 'scope'], 'uq_cti_fd_sync_state_scope');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cti_fd_sync_state');
        Schema::dropIfExists('cti_fd_contact_phones');
        Schema::dropIfExists('cti_fd_open_tickets');
    }
};
