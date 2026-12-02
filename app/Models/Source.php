<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Source extends Model
{
    protected $attributes = [
        'status' => 'active',
    ];

    protected $fillable = [
        'device_id', 'name', 'type', 'status', 'config', 'last_event_at',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'last_event_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
