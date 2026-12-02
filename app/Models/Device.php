<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Device extends Model
{
    protected $fillable = [
        'uuid', 'name', 'hostname', 'platform', 'ip_address',
        'agent_version', 'agent_token_hash', 'metadata', 'last_seen_at', 'disabled_at',
    ];

    protected $hidden = ['agent_token_hash'];

    protected $appends = ['status'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'last_seen_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function sources(): HasMany
    {
        return $this->hasMany(Source::class);
    }

    public function getStatusAttribute(): string
    {
        if ($this->disabled_at !== null) {
            return 'disabled';
        }

        if ($this->last_seen_at === null) {
            return 'pending';
        }

        return $this->last_seen_at->greaterThanOrEqualTo(now()->subMinutes(5))
            ? 'online'
            : 'offline';
    }
}
