<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Device extends Model
{
    protected $fillable = [
        'uuid', 'name', 'hostname', 'platform', 'ip_address',
        'agent_version', 'agent_token_hash', 'metadata', 'last_seen_at', 'disabled_at',
        'availability_method', 'last_probe_at', 'last_probe_success_at',
        'enrollment_status', 'machine_id', 'enrolled_at', 'agent_health', 'agent_health_at',
    ];

    protected $hidden = ['agent_token_hash'];

    protected $appends = ['status', 'health_issues'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'last_seen_at' => 'datetime',
            'disabled_at' => 'datetime',
            'last_probe_at' => 'datetime',
            'last_probe_success_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'agent_health' => 'array',
            'agent_health_at' => 'datetime',
        ];
    }

    public function sources(): HasMany
    {
        return $this->hasMany(Source::class);
    }

    /**
     * ip_address also drives syslog attribution and ping checks, so an agent's request IP may
     * only fill an empty value, or follow a self-enrolled machine that has no syslog source.
     */
    public function ipFromAgent(?string $requestIp): ?string
    {
        $follows = blank($this->ip_address) || (
            $this->machine_id !== null
            && $this->availability_method !== 'icmp'
            && ! $this->sources()->where('type', 'syslog')->exists()
        );

        return $follows ? $requestIp : $this->ip_address;
    }

    /**
     * Problems an agent reported about itself that mean events may be missing.
     *
     * @return list<string>
     */
    public function getHealthIssuesAttribute(): array
    {
        $h = $this->agent_health;
        if (! is_array($h)) {
            return [];
        }

        $issues = [];
        if (! empty($h['audit_gaps'])) {
            $issues[] = 'audit_off';
        }
        if (! empty($h['channels_failed']) || ! empty($h['channels_stopped']) || ($h['log_source'] ?? null) === 'none') {
            $issues[] = 'channels_failed';
        }
        if (($h['spool_bytes'] ?? 0) > 50 * 1024 * 1024) {
            $issues[] = 'backlog';
        }
        if (($h['dropped_total'] ?? 0) > 0) {
            $issues[] = 'dropped';
        }

        return $issues;
    }

    public function getStatusAttribute(): string
    {
        if ($this->disabled_at !== null) {
            return 'disabled';
        }

        if ($this->enrollment_status === 'pending') {
            return 'unapproved';
        }

        if ($this->availability_method === 'icmp') {
            if ($this->last_probe_at === null) {
                return 'pending';
            }

            return $this->last_probe_success_at !== null
                && $this->last_probe_success_at->greaterThanOrEqualTo(now()->subMinutes(2))
                ? 'online'
                : 'offline';
        }

        if ($this->last_seen_at === null) {
            return 'pending';
        }

        return $this->last_seen_at->greaterThanOrEqualTo(now()->subMinutes(5))
            ? 'online'
            : 'offline';
    }
}
