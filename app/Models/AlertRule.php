<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AlertRule extends Model
{
    public const TYPES = ['event_threshold', 'device_offline'];

    public const SEVERITIES = ['info', 'warning', 'critical'];

    public const GROUP_BY = ['peer_ip', 'actor', 'hostname', 'source_ip'];

    public const CONDITION_KEYS = ['activity', 'severity_max', 'q', 'device_id', 'hostname'];

    protected $fillable = [
        'name', 'type', 'enabled', 'severity', 'conditions', 'group_by',
        'threshold', 'window_minutes', 'cooldown_minutes', 'channel_ids',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'conditions' => 'array',
            'channel_ids' => 'array',
            'threshold' => 'integer',
            'window_minutes' => 'integer',
            'cooldown_minutes' => 'integer',
        ];
    }
}
