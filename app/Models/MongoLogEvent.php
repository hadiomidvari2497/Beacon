<?php

namespace App\\Models;

use App\\Logs\\LogExplainer;
use Illuminate\\Support\\Facades\\Date;
use MongoDB\\Laravel\\Eloquent\\Model as MongoModel;

class MongoLogEvent extends MongoModel
{
    public const SEVERITIES = LogEvent::SEVERITIES;

    protected $connection = 'mongodb';

    protected $collection = 'log_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'occurred_at' => 'datetime',
            'facility' => 'integer',
            'severity' => 'integer',
            'device_id' => 'integer',
            'source_id' => 'integer',
            'vendor_data' => 'array',
        ];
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
        $device = $this->device_id ? Device::query()->find($this->device_id) : null;

        $data = [
            'id' => (string) $this->getKey(),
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
            'device' => $device ? ['uuid' => $device->uuid, 'name' => $device->name] : null,
        ];

        if ($withRaw) {
            $data['raw'] = $this->raw;
            $data['format'] = $this->format;
        }

        return $data;
    }
}