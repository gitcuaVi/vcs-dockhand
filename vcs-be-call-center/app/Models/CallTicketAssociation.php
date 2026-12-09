<?php

namespace App\Models;

use App\Services\CtiAuth\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;

/**
 * Liên kết cuộc gọi ↔ Ticket Freshdesk, khoá theo tenant (finding A4 review DH01):
 * - Request có token CTI: mọi truy vấn tự lọc theo tenant trong token (global scope 'tenant').
 * - Bản ghi mới tự gán tenant_id (token, không có thì tenant đầu tiên).
 * Lệnh chạy nền không có token nên không bị lọc, như trước.
 */
class CallTicketAssociation extends BaseModel
{
    protected $table = 'call_ticket_associations';

    protected $primaryKey = 'id';

    protected $fillable = [
        'call_uniqueid',
        'ticket_id',
        'previous_ticket_id',
        'ticket_subject',
        'contact_id',
        'contact_name',
        'customer_phone',
        'direction',
        'agent_extension',
        'agent_name',
        'duration_seconds',
        'recording_url',
        'is_missed_call',
        'missed_reason',
        'status',
        'reassign_reason',
        'reassigned_by',
        'freshdesk_note_id',
        'tenant_id',
        'created_at',
    ];

    protected $casts = [
        'is_missed_call' => 'boolean',
        'duration_seconds' => 'integer',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $tenantId = CurrentTenant::fromToken();
            if ($tenantId !== null) {
                $query->where($query->getModel()->getTable().'.tenant_id', $tenantId);
            }
        });

        static::creating(function (self $association): void {
            if (empty($association->tenant_id)) {
                $association->tenant_id = CurrentTenant::forWrite();
            }
        });
    }
}
