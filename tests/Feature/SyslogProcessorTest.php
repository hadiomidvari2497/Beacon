<?php

namespace Tests\Feature;

use App\Ingest\DeviceResolver;
use App\Ingest\Queue\ArrayIngestQueue;
use App\Ingest\Store\DatabaseLogStore;
use App\Ingest\Store\LogStore;
use App\Ingest\Syslog\SyslogParser;
use App\Ingest\SyslogProcessor;
use App\Models\Device;
use App\Models\LogEvent;
use App\Models\Source;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class SyslogProcessorTest extends TestCase
{
    use RefreshDatabase;

    private function device(string $ip = '10.10.0.1', ?string $disabledAt = null): Device
    {
        return Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Core Router',
            'platform' => 'Cisco IOS',
            'ip_address' => $ip,
            'agent_token_hash' => hash('sha256', Str::random(32)),
            'disabled_at' => $disabledAt,
        ]);
    }

    private function item(string $ip, string $raw, string $protocol = 'udp'): array
    {
        return [
            'ip' => $ip,
            'protocol' => $protocol,
            'received_at' => '2026-12-07 10:00:05.250000',
            'raw' => $raw,
        ];
    }

    private function processor(ArrayIngestQueue $queue, bool $acceptUnknown = false, ?LogStore $store = null): SyslogProcessor
    {
        return new SyslogProcessor(
            $queue,
            new SyslogParser,
            $store ?? new DatabaseLogStore,
            new DeviceResolver(0),
            $acceptUnknown,
        );
    }

    public function test_events_from_a_registered_device_are_parsed_stored_and_mark_it_alive(): void
    {
        $device = $this->device();
        $source = Source::create(['device_id' => $device->id, 'name' => 'Syslog', 'type' => 'syslog']);
        $queue = new ArrayIngestQueue;
        $queue->push([$this->item('10.10.0.1', '<189>124: *Dec  7 10:00:00.123: %LINK-3-UPDOWN: Interface Gi0/1, changed state to down')]);

        $processed = $this->processor($queue)->processBatch(100);

        $this->assertSame(1, $processed);
        $event = LogEvent::firstOrFail();
        $this->assertSame($device->id, $event->device_id);
        $this->assertSame($source->id, $event->source_id);
        $this->assertSame(5, $event->severity);
        $this->assertSame(23, $event->facility);
        $this->assertSame('rfc3164', $event->format);
        $this->assertStringContainsString('%LINK-3-UPDOWN', $event->message);
        $this->assertStringContainsString('<189>124:', $event->raw);
        $this->assertSame('2026-12-07 10:00:05', $event->received_at->format('Y-m-d H:i:s'));
        $this->assertNotNull($device->fresh()->last_seen_at);
        $this->assertNotNull($source->fresh()->last_event_at);
        $this->assertSame(0, $queue->length());
        $this->assertSame(1, $queue->stats()['stored']);
    }

    public function test_events_from_unknown_or_disabled_sources_are_dropped_by_default(): void
    {
        $this->device('10.10.0.2', now()->toDateTimeString());
        $queue = new ArrayIngestQueue;
        $queue->push([
            $this->item('203.0.113.9', '<13>Dec  7 10:00:00 stranger app: hello'),
            $this->item('10.10.0.2', '<13>Dec  7 10:00:00 disabled app: hello'),
        ]);

        $this->processor($queue)->processBatch(100);

        $this->assertSame(0, LogEvent::count());
        $this->assertSame(2, $queue->stats()['dropped_unknown_source']);
    }

    public function test_unknown_sources_can_be_accepted_explicitly(): void
    {
        $queue = new ArrayIngestQueue;
        $queue->push([$this->item('203.0.113.9', '<13>Dec  7 10:00:00 stranger app: hello')]);

        $this->processor($queue, acceptUnknown: true)->processBatch(100);

        $event = LogEvent::firstOrFail();
        $this->assertNull($event->device_id);
        $this->assertSame('203.0.113.9', $event->source_ip);
        $this->assertSame('stranger', $event->hostname);
    }

    public function test_garbage_input_is_stored_as_a_raw_event_instead_of_failing(): void
    {
        $this->device();
        $queue = new ArrayIngestQueue;
        $queue->push([$this->item('10.10.0.1', "no priority here \xFF\xFE", 'tcp')]);

        $this->processor($queue)->processBatch(100);

        $event = LogEvent::firstOrFail();
        $this->assertSame('raw', $event->format);
        $this->assertSame('tcp', $event->protocol);
        $this->assertSame(5, $event->severity);
    }

    public function test_a_failed_insert_returns_the_claimed_messages_to_the_queue(): void
    {
        $this->device();
        $queue = new ArrayIngestQueue;
        $queue->push([
            $this->item('10.10.0.1', '<13>Dec  7 10:00:00 host app: one'),
            $this->item('10.10.0.1', '<13>Dec  7 10:00:00 host app: two'),
        ]);

        $failing = new class implements LogStore
        {
            public function insert(array $rows): void
            {
                throw new RuntimeException('database is down');
            }

            public function search(array $filters, int $perPage): CursorPaginator
            {
                throw new RuntimeException('not used');
            }

            public function find(string $id): ?object
            {
                return null;
            }

            public function thresholdGroups(array $conditions, DateTimeInterface $since, ?string $groupBy, int $threshold): array
            {
                return [];
            }

            public function networkActivityRows(DateTimeInterface $since): array
            {
                return [];
            }

            public function networkSummary(DateTimeInterface $since): array
            {
                return ['hosts' => 0, 'total_events' => 0, 'activity_events' => 0];
            }

            public function prune(DateTimeInterface $before, int $chunkSize = 10000): int
            {
                return 0;
            }
        };

        try {
            $this->processor($queue, store: $failing)->processBatch(100);
            $this->fail('Expected the insert failure to propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('database is down', $e->getMessage());
        }

        $this->assertSame(2, $queue->length());
        $this->assertSame(0, LogEvent::count());

        $this->processor($queue)->processBatch(100);

        $this->assertSame(2, LogEvent::count());
        $this->assertSame(0, $queue->length());
    }

    public function test_device_resolver_matches_ipv4_mapped_and_compressed_ipv6_addresses(): void
    {
        $v4 = $this->device('192.0.2.7');
        $v6 = $this->device('2001:0db8:0000:0000:0000:0000:0000:0001');
        $resolver = new DeviceResolver(0);

        $this->assertSame($v4->id, $resolver->resolve('::ffff:192.0.2.7')['device_id']);
        $this->assertSame($v6->id, $resolver->resolve('2001:db8::1')['device_id']);
        $this->assertNull($resolver->resolve('192.0.2.8'));
    }

    public function test_vendor_messages_are_turned_into_structured_fields(): void
    {
        $this->device('10.10.0.1');
        $queue = new ArrayIngestQueue;
        $queue->push([
            $this->item('10.10.0.1', '<187>125: Dec  7 10:00:01: %SEC_LOGIN-4-LOGIN_FAILED: Login failed [user: admin] [Source: 203.0.113.9] [localport: 22] [Reason: Login Authentication Failed]'),
            $this->item('10.10.0.1', '<189>126: Dec  7 10:00:02: %LINK-3-UPDOWN: Interface GigabitEthernet0/1, changed state to down'),
            $this->item('10.10.0.1', '<13>Dec  7 10:00:03 core app: nothing structured here'),
        ]);

        $this->processor($queue)->processBatch(100);

        $failed = LogEvent::where('activity', 'logon_failed')->firstOrFail();
        $this->assertSame('admin', $failed->actor);
        $this->assertSame('203.0.113.9', $failed->peer_ip);
        $this->assertSame(22, $failed->port);

        $link = LogEvent::where('activity', 'link_down')->firstOrFail();
        $this->assertSame('GigabitEthernet0/1', $link->actor);

        $plain = LogEvent::whereNull('activity')->firstOrFail();
        $this->assertNull($plain->peer_ip);
        $this->assertNull($plain->actor);
    }

    public function test_devices_that_omit_their_name_get_the_registered_device_name(): void
    {
        $device = $this->device('10.10.0.1');
        $device->forceFill(['hostname' => 'rtr-core-01'])->save();
        $queue = new ArrayIngestQueue;
        $queue->push([$this->item('10.10.0.1', '<189>124: Dec  7 10:00:00: %SYS-5-CONFIG_I: Configured from console by admin')]);

        $this->processor($queue)->processBatch(100);

        $event = LogEvent::firstOrFail();
        $this->assertSame('rtr-core-01', $event->hostname);
        $this->assertSame('config_change', $event->activity);
    }

    public function test_fortigate_traffic_fields_are_persisted_as_structured_vendor_data(): void
    {
        $device = $this->device('10.10.0.40');
        Source::create(['device_id' => $device->id, 'name' => 'Syslog', 'type' => 'syslog']);
        $queue = new ArrayIngestQueue;
        $queue->push([$this->item(
            '10.10.0.40',
            '<189>Dec 15 12:00:00 fortigate date=2026-12-15 time=12:00:00 type=traffic subtype=forward srcip=10.1.2.3 dstip=203.0.113.8 srcport=51514 dstport=443 proto=6 service="HTTPS" action=accept policyid=12 srcintf="lan" dstintf="wan1" sentbyte=1200 rcvdbyte=8400 sentpkt=10 rcvdpkt=12 duration=60 sessionid=98765',
        )]);

        $this->processor($queue)->processBatch(100);

        $event = LogEvent::firstOrFail();
        $this->assertSame('fw_log', $event->activity);
        $this->assertSame([
            'srcip' => '10.1.2.3',
            'dstip' => '203.0.113.8',
            'srcport' => 51514,
            'dstport' => 443,
            'proto' => 6,
            'service' => 'HTTPS',
            'action' => 'accept',
            'policyid' => 12,
            'srcintf' => 'lan',
            'dstintf' => 'wan1',
            'sentbyte' => 1200,
            'rcvdbyte' => 8400,
            'sentpkt' => 10,
            'rcvdpkt' => 12,
            'duration' => 60,
            'sessionid' => 98765,
        ], $event->vendor_data);
    }
}
