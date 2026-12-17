<?php

namespace App\Ingest;

use App\Ingest\Parsers\LogEnricher;
use App\Ingest\Queue\IngestQueue;
use App\Ingest\Store\LogStore;
use App\Ingest\Syslog\SyslogParser;
use App\Models\Device;
use App\Models\Source;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Drains the ingest queue: parse, attribute to a device, store, acknowledge.
 * Events from unknown sender IPs are dropped unless acceptUnknownSources is on.
 */
final class SyslogProcessor
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    private readonly DateTimeZone $utc;

    private readonly LogEnricher $enricher;

    public function __construct(
        private readonly IngestQueue $queue,
        private readonly SyslogParser $parser,
        private readonly LogStore $store,
        private readonly DeviceResolver $resolver,
        private readonly bool $acceptUnknownSources = false,
        ?LogEnricher $enricher = null,
    ) {
        $this->utc = new DateTimeZone('UTC');
        $this->enricher = $enricher ?? LogEnricher::default();
    }

    /**
     * @return int number of items taken from the queue
     */
    public function processBatch(int $size): int
    {
        $items = $this->queue->claim($size);

        if ($items === []) {
            return 0;
        }

        $rows = [];
        $dropped = 0;
        $unknown = [];
        $lastEvent = ['devices' => [], 'sources' => []];

        foreach ($items as $item) {
            $ip = (string) ($item['ip'] ?? '');
            $match = $this->resolver->resolve($ip);

            if ($match === null && ! $this->acceptUnknownSources) {
                $dropped++;
                $unknown[$ip] = ($unknown[$ip] ?? 0) + 1;

                continue;
            }

            $receivedAt = $this->receivedAt($item['received_at'] ?? null);
            $message = $this->parser->parse((string) ($item['raw'] ?? ''), $receivedAt);
            $parsed = $this->enricher->enrich($message->message, $message->appName);

            $rows[] = [
                'device_id' => $match['device_id'] ?? null,
                'source_id' => $match['source_id'] ?? null,
                'received_at' => $receivedAt->format(self::FORMAT),
                'occurred_at' => $message->occurredAt?->format(self::FORMAT),
                'source_ip' => DeviceResolver::normalize($ip),
                // Many devices (Cisco, MikroTik) omit their name; fall back to the registered device name.
                'hostname' => $message->hostname ?? ($match['name'] ?? null),
                'facility' => $message->facility,
                'severity' => $message->severity,
                'app_name' => $message->appName === null ? null : mb_strcut($message->appName, 0, 64, 'UTF-8'),
                'protocol' => (string) ($item['protocol'] ?? 'udp'),
                'format' => $message->format,
                'message' => $message->message,
                'raw' => (string) ($item['raw'] ?? ''),
                'activity' => $parsed?->activity,
                'peer_ip' => $parsed?->peerIp,
                'port' => $parsed?->port,
                'actor' => $parsed?->actor,
                'vendor_data' => ($parsed?->context ?? []) === [] ? null : json_encode($parsed->context, JSON_THROW_ON_ERROR),
            ];

            if ($match !== null) {
                $stamp = $receivedAt->format(self::FORMAT);
                $lastEvent['devices'][$match['device_id']] = $stamp;
                if ($match['source_id'] !== null) {
                    $lastEvent['sources'][$match['source_id']] = $stamp;
                }
            }
        }

        try {
            if ($rows !== []) {
                $this->store->insert($rows);
                $this->touchLiveness($lastEvent);
            }
        } catch (Throwable $e) {
            $this->queue->recover();

            throw $e;
        }

        $this->queue->acknowledge();

        if ($rows !== []) {
            $this->queue->incrementStat('stored', count($rows));
        }

        if ($dropped > 0) {
            $this->queue->incrementStat('dropped_unknown_source', $dropped);
            Log::warning('Dropped syslog events from unregistered sources', [
                'count' => $dropped,
                'sources' => $unknown,
                'hint' => 'Register the device with this IP address, or set BEACON_INGEST_ACCEPT_UNKNOWN=true.',
            ]);
        }

        return count($items);
    }

    /**
     * Syslog devices have no agent heartbeat, so incoming events count as liveness.
     *
     * @param  array{devices: array<int, string>, sources: array<int, string>}  $lastEvent
     */
    private function touchLiveness(array $lastEvent): void
    {
        foreach ($lastEvent['devices'] as $deviceId => $stamp) {
            Device::query()->whereKey($deviceId)->update(['last_seen_at' => $stamp]);
        }

        foreach ($lastEvent['sources'] as $sourceId => $stamp) {
            Source::query()->whereKey($sourceId)->update(['last_event_at' => $stamp]);
        }
    }

    private function receivedAt(mixed $value): DateTimeImmutable
    {
        if (is_string($value)) {
            $parsed = DateTimeImmutable::createFromFormat(self::FORMAT, $value, $this->utc);
            if ($parsed !== false) {
                return $parsed;
            }
        }

        return new DateTimeImmutable('now', $this->utc);
    }
}
