<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationChannel extends Model
{
    public const TYPES = ['telegram', 'email', 'webhook'];

    protected $fillable = ['name', 'type', 'config', 'enabled'];

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
            'enabled' => 'boolean',
        ];
    }

    /**
     * Secrets are write-only: the API shows only the last characters.
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        $config = $this->config ?? [];

        foreach (['bot_token', 'secret'] as $secret) {
            if (! empty($config[$secret])) {
                $config[$secret] = '••••'.substr((string) $config[$secret], -4);
            }
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'enabled' => $this->enabled,
            'config' => $config,
            'created_at' => $this->created_at,
        ];
    }
}
