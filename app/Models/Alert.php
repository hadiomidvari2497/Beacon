<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Alert extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'fired_at' => 'datetime',
            'resolved_at' => 'datetime',
            'notified' => 'boolean',
            'count' => 'integer',
        ];
    }
}
