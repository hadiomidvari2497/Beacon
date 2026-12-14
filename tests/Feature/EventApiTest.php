<?php

namespace Tests\Feature;

use App\Ingest\Queue\ArrayIngestQueue;
use App\Ingest\Queue\IngestQueue;
use App\Models\Device;
use App\Models\LogEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesApiTokens;
use Tests\TestCase;

class EventApiTest extends TestCase
{
    use CreatesApiTokens, RefreshDatabase;

    private function event(array $overrides = []): LogEvent
    {
        static $counter = 0;
        $counter++;

        return LogEvent::create([
            'device_id' => null,
            'source_id' => null,
            'received_at' => sprintf('2026-12-07 10:00:%02d.000000', $counter % 60),
            'occurred_at' => null,
            'source_ip' => '10.10.0.1',
            'hostname' => 'rtr-core-01',
            'facility' => 23,
            'severity' => 6,
            'app_name' => null,
            'protocol' => 'udp',
            'format' => 'rfc3164',
            'message' => 'event '.$counter,
            'raw' => '<190>event '.$counter,
            ...$overrides,
        ]);
    }

    public function test_events_require_authentication_and_any_role_can_read_them(): void
    {
        $this->getJson('/api/events')->assertUnauthorized();

        $this->event(['message' => 'hello world']);

        $this->withToken($this->tokenFor('viewer'))
            ->getJson('/api/events')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.message', 'hello world')
            ->assertJsonPath('data.0.severity_label', 'info')
            ->assertJsonMissingPath('data.0.raw');
    }

    public function test_event_api_includes_a_plain_language_explanation_without_changing_the_message(): void
    {
        $message = '%LINK-3-UPDOWN: Interface Gi0/1, changed state to down';
        $event = $this->event(['message' => $message, 'severity' => 3]);

        $this->withToken($this->tokenFor('viewer'))
            ->getJson('/api/events/'.$event->id)
            ->assertOk()
            ->assertJsonPath('data.message', $message)
            ->assertJsonPath('data.explanation.matched', true)
            ->assertJsonPath('data.explanation.category', 'network')
            ->assertJsonPath('data.explanation.summary', 'اتصال یک رابط شبکه قطع شده است.');
    }

    public function test_events_can_be_filtered(): void
    {
        $device = Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Edge MikroTik',
            'platform' => 'MikroTik',
            'ip_address' => '10.10.0.2',
            'agent_token_hash' => hash('sha256', 'x'),
        ]);
        $this->event(['device_id' => $device->id, 'severity' => 3, 'message' => 'link down on ether2', 'source_ip' => '10.10.0.2', 'hostname' => 'mt-edge']);
        $this->event(['severity' => 6, 'message' => 'user logged in']);
        $this->event(['severity' => 4, 'message' => '100% cpu_load warning']);
        $token = $this->tokenFor('operator');

        $this->withToken($token)->getJson('/api/events?device='.$device->uuid)
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device.name', 'Edge MikroTik');

        $this->withToken($token)->getJson('/api/events?severity_max=4')
            ->assertOk()->assertJsonCount(2, 'data');

        $this->withToken($token)->getJson('/api/events?q=LOGGED')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.message', 'user logged in');

        $this->withToken($token)->getJson('/api/events?q='.urlencode('100%'))
            ->assertOk()->assertJsonCount(1, 'data');

        $this->withToken($token)->getJson('/api/events?q='.urlencode('%'))
            ->assertOk()->assertJsonCount(1, 'data');

        $this->withToken($token)->getJson('/api/events?hostname=mt-edge')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->withToken($token)->getJson('/api/events?source_ip=10.10.0.2')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->withToken($token)->getJson('/api/events?from=2026-12-07T11:00:00Z')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $token = $this->tokenFor('viewer');

        $this->withToken($token)->getJson('/api/events?severity_max=9')->assertStatus(422);
        $this->withToken($token)->getJson('/api/events?device='.Str::uuid())->assertStatus(422);
        $this->withToken($token)->getJson('/api/events?per_page=1000')->assertStatus(422);
    }

    public function test_events_use_cursor_pagination_newest_first(): void
    {
        foreach (range(1, 5) as $i) {
            $this->event(['received_at' => sprintf('2026-12-07 10:00:%02d.000000', $i), 'message' => "m{$i}"]);
        }
        $token = $this->tokenFor('viewer');

        $first = $this->withToken($token)->getJson('/api/events?per_page=2')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.message', 'm5')
            ->assertJsonPath('data.1.message', 'm4');

        $cursor = $first->json('meta.next_cursor');
        $this->assertNotNull($cursor);

        $this->withToken($token)->getJson('/api/events?per_page=2&cursor='.urlencode($cursor))
            ->assertOk()
            ->assertJsonPath('data.0.message', 'm3')
            ->assertJsonPath('data.1.message', 'm2');
    }

    public function test_single_event_includes_the_raw_message(): void
    {
        $event = $this->event(['raw' => '<13>original raw line']);

        $this->withToken($this->tokenFor('viewer'))
            ->getJson('/api/events/'.$event->id)
            ->assertOk()
            ->assertJsonPath('data.raw', '<13>original raw line')
            ->assertJsonPath('data.format', 'rfc3164');
    }

    public function test_ingest_status_is_limited_to_admin_and_operator(): void
    {
        $queue = new ArrayIngestQueue;
        $queue->push([['ip' => '10.0.0.1', 'raw' => 'x']]);
        $queue->incrementStat('stored', 7);
        $queue->heartbeat('receiver');
        $this->app->instance(IngestQueue::class, $queue);

        $this->withToken($this->tokenFor('viewer'))->getJson('/api/ingest/status')->assertForbidden();

        $this->withToken($this->tokenFor('operator'))->getJson('/api/ingest/status')
            ->assertOk()
            ->assertJsonPath('receiver.alive', true)
            ->assertJsonPath('worker.alive', false)
            ->assertJsonPath('queue_length', 1)
            ->assertJsonPath('counters.stored', 7);
    }

    public function test_prune_command_removes_only_events_past_retention(): void
    {
        $this->event(['received_at' => now()->subDays(40)->format('Y-m-d H:i:s.u'), 'message' => 'old']);
        $this->event(['received_at' => now()->subDays(2)->format('Y-m-d H:i:s.u'), 'message' => 'recent']);

        $this->artisan('beacon:logs-prune', ['--days' => 30])->assertExitCode(0);

        $this->assertSame(['recent'], LogEvent::pluck('message')->all());

        $this->artisan('beacon:logs-prune', ['--days' => 0])->assertExitCode(0);
        $this->assertSame(1, LogEvent::count());
    }

    public function test_structured_fields_are_returned_and_filterable(): void
    {
        $this->event(['activity' => 'logon_failed', 'actor' => 'admin', 'peer_ip' => '203.0.113.9', 'port' => 22, 'message' => 'login failed']);
        $this->event(['activity' => 'logon_failed', 'actor' => 'root', 'peer_ip' => '203.0.113.10', 'port' => 22]);
        $this->event(['activity' => 'link_down', 'actor' => 'Gi0/1']);
        $token = $this->tokenFor('viewer');

        $this->withToken($token)->getJson('/api/events?activity=logon_failed')
            ->assertOk()->assertJsonCount(2, 'data');

        $this->withToken($token)->getJson('/api/events?activity=logon_failed&peer_ip=203.0.113.9')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.activity', 'logon_failed')
            ->assertJsonPath('data.0.actor', 'admin')
            ->assertJsonPath('data.0.peer_ip', '203.0.113.9')
            ->assertJsonPath('data.0.port', 22);

        $this->withToken($token)->getJson('/api/events?actor=Gi0/1')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.activity', 'link_down');

        $this->withToken($token)->getJson('/api/events?peer_ip=not-an-ip')->assertStatus(422);
    }
}
