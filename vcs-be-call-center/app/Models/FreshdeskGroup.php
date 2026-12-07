<?php

namespace App\Models;

class FreshdeskGroup extends BaseModel
{
    protected $table = 'freshdesk_groups';

    protected $primaryKey = 'group_id';

    public $incrementing = false;

    protected $keyType = 'bigint';

    protected $fillable = [
        'group_id',
        'group_name',
        'agent_ids',
        'status',
    ];

    protected $casts = [
        'group_id' => 'integer',
        'agent_ids' => 'array',
    ];
}
