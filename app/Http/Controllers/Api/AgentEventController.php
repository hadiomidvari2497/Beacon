<?php

namespace App\Http\Controllers\Api;

use App\Ingest\Store\LogStore;
use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Authenticated HTTPS ingestion for endpoint agents (batches of structured events).
 */
class AgentEventController
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    private const MAX_BODY_BYTES = 4_000_000;

    public function __invoke(Request $request, LogStore $store): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('beaconDevice');

        if ($device->enrollment_status !== 'approved') {
            return response()->json([
                'status' => 'pending_approval',
                'message' => 'This device is waiting for approval in Beacon.',
            ], 403);
        }

        abort_if(strlen($request->getContent()) > self::MAX_BODY_BYTES, 413, 'Batch too large.');

        $payload = $request->validate([
            'events' => ['required', 'array', 'min:1', 'max:500'],
            'events.*.occurred_at' => ['nullable', 'date'],
            'events.*.severity' => ['nullable', 'integer', 'between:0,7'],
            'events.*.category' => ['required', 'string', 'max:40'],
            'events.*.message' => ['required', 'string', 'max:8000'],
            'events.*.data' => ['nullable', 'array'],
        ]);

        $now = CarbonImmutable::now('UTC');
        $rows = [];

        foreach ($payload['events'] as $event) {
            $rows[] = [
                'device_id' => $device->id,
                'source_id' => null,
                'received_at' => $now->format(self::FORMAT),
                'occurred_at' => $this->occurredAt($event['occurred_at'] ?? null),
                'source_ip' => (string) $request->ip(),
                'hostname' => $device->hostname,
                'facility' => null,
                'severity' => $event['severity'] ?? 6,
                'app_name' => mb_strcut($event['category'], 0, 64, 'UTF-8'),
                'protocol' => 'https',
                'format' => 'agent',
                'message' => $event['message'],
                'activity' => $this->text($event['data']['activity'] ?? null, 32),
                'peer_ip' => $this->text($event['data']['peer_ip'] ?? null, 45),
                'port' => $this->port($event['data']['port'] ?? null),
                'actor' => $this->text($event['data']['actor'] ?? null, 190),
                'vendor_data' => $this->context($event['data'] ?? []),
                'raw' => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ];
        }

        $store->insert($rows);

        $device->forceFill(['last_seen_at' => now(), 'ip_address' => $device->ipFromAgent($request->ip())])->save();

        return response()->json(['status' => 'ok', 'accepted' => count($rows)], 202);
    }

    private function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return mb_strcut($value, 0, $max, 'UTF-8');
    }

    /** Program and host/site names shown next to a connection. */
    private function context(array $data): ?string
    {
        $image = $this->text($data['image'] ?? null, 500);
        $context = array_filter([
            'process' => $image === null ? null : $this->text(basename(str_replace('\\', '/', $image)), 190),
            'hostname' => $this->text($data['domain'] ?? null, 190),
        ]);

        return $context === [] ? null : json_encode($context, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function port(mixed $value): ?int
    {
        $port = is_numeric($value) ? (int) $value : null;

        return $port !== null && $port >= 0 && $port <= 65535 ? $port : null;
    }

    private function occurredAt(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc()->format(self::FORMAT);
        } catch (Throwable) {
            return null;
        }
    }
}
