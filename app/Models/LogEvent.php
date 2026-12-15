<?php

namespace App\Models;

use App\Logs\LogExplainer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LogEvent extends Model
{
    public const SEVERITIES = [
        0 => 'emergency',
        1 => 'alert',
        2 => 'critical',
        3 => 'error',
        4 => 'warning',
        5 => 'notice',
        6 => 'info',
        7 => 'debug',
    ];

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'occurred_at' => 'datetime',
            'facility' => 'integer',
            'severity' => 'integer',
            'vendor_data' => 'array',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function severityLabel(): ?string
    {
        return $this->severity === null ? null : (self::SEVERITIES[$this->severity] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toApi(bool $withRaw = false): array
    {
        $data = [
            'id' => $this->id,
            'received_at' => $this->received_at,
            'occurred_at' => $this->occurred_at,
            'source_ip' => $this->source_ip,
            'hostname' => $this->hostname,
            'facility' => $this->facility,
            'severity' => $this->severity,
            'severity_label' => $this->severityLabel(),
            'app_name' => $this->app_name,
            'protocol' => $this->protocol,
            'message' => $this->message,
            'activity' => $this->activity,
            'actor' => $this->actor,
            'peer_ip' => $this->peer_ip,
            'port' => $this->port,
            'vendor_data' => $this->vendor_data,
            'explanation' => app(LogExplainer::class)->explain($this->message, $this->app_name, $this->severity),
            'device' => $this->device ? ['uuid' => $this->device->uuid, 'name' => $this->device->name] : null,
        ];

        if ($withRaw) {
            $data['raw'] = $this->raw;
            $data['format'] = $this->format;
        }

        return $data;
    }
}
