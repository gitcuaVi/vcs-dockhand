<?php

namespace App\Models;

class CallFlowSession extends BaseModel
{
    protected $table = 'call_flow_sessions';

    protected $primaryKey = 'id';

    const FLOW_NORMAL = 'normal';

    const FLOW_INTERNAL = 'internal';

    const FLOW_BLIND_TRANSFER = 'blind_transfer';

    const FLOW_CONSULTATION = 'consultation';

    const FLOW_ATTENDED_TRANSFER = 'attended_transfer';

    const FLOW_CONFERENCE = 'conference';

    const STATUS_INITIATED = 'initiated';

    const STATUS_RINGING = 'ringing';

    const STATUS_CONSULTING = 'consulting';

    const STATUS_ACTIVE = 'active';

    const STATUS_COMPLETED = 'completed';

    const STATUS_CANCELLED = 'cancelled';

    const STATUS_FAILED = 'failed';

    const STATUS_ENDED = 'ended';

    protected $fillable = [
        'tenant_id',
        'root_call_id',
        'canonical_call_uniqueid',
        'customer_call_id',
        'current_leg_id',
        'customer_phone',
        'flow_type',
        'flow_status',
        'status',
        'source_extension',
        'from_extension',
        'target_extension',
        'to_extension',
        'current_owner_extension',
        'ticket_id',
        'answered',
        'customer_connected',
        'wrapup_processed',
        'room_id',
        'left_agents',
        'ticket_granted_agent',
        'ended_at',
    ];

    protected $casts = [
        'tenant_id' => 'integer',
        'left_agents' => 'array',
        'answered' => 'boolean',
        'customer_connected' => 'boolean',
        'wrapup_processed' => 'boolean',
    ];
}
