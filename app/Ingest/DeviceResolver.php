<?php

namespace App\Ingest;

use App\Models\Device;
use App\Models\Source;

/**
 * Maps a sender IP address to a registered, enabled device (and its first
 * active syslog source). The map is cached in memory and refreshed on a TTL.
 */
final class DeviceResolver
{
    /** @var array<string, array{device_id: int, source_id: int|null, name: string|null}> */
    private array $map = [];

    private int $loadedAt = 0;

    public function __construct(private readonly int $ttlSeconds = 30) {}

    /**
     * @return array{device_id: int, source_id: int|null, name: string|null}|null
     */
    public function resolve(string $ip): ?array
    {
        $this->refreshIfStale();

        return $this->map[self::normalize($ip)] ?? null;
    }

    public function refresh(): void
    {
        $sources = [];
        foreach (Source::query()
            ->where('type', 'syslog')
            ->where('status', 'active')
            ->orderBy('id')
            ->get(['id', 'device_id']) as $source) {
            $sources[$source->device_id] ??= $source->id;
        }

        $map = [];
        foreach (Device::query()
            ->whereNull('disabled_at')
            ->where('enrollment_status', 'approved')
            ->whereNotNull('ip_address')
            ->get(['id', 'ip_address', 'name', 'hostname']) as $device) {
            $map[self::normalize((string) $device->ip_address)] = [
                'device_id' => $device->id,
                'source_id' => $sources[$device->id] ?? null,
                'name' => ($device->hostname ?: $device->name) ?: null,
            ];
        }

        $this->map = $map;
        $this->loadedAt = time();
    }

    public static function normalize(string $ip): string
    {
        $ip = trim($ip);
        if (str_starts_with(strtolower($ip), '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return substr($ip, 7);
        }

        $packed = @inet_pton($ip);

        return $packed === false ? $ip : (string) inet_ntop($packed);
    }

    private function refreshIfStale(): void
    {
        if ($this->loadedAt === 0 || time() - $this->loadedAt >= $this->ttlSeconds) {
            $this->refresh();
        }
    }
}
