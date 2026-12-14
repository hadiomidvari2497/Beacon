<?php

namespace Tests\Feature;

use App\Alerting\AlertEngine;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Device;
use App\Models\LogEvent;
use App\Models\NotificationChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AlertEngineTest extends TestCase
{
    use RefreshDatabase;

    private function telegram(array $overrides = []): NotificationChannel
    {
        return NotificationChannel::create([
            'name' => 'Ops Telegram',
            'type' => 'telegram',
            'config' => ['bot_token' => '123:SECRET', 'chat_id' => '-1001'],
            'enabled' => true,
            ...$overrides,
        ]);
    }

    private function event(array $overrides = []): void
    {
        LogEvent::create([
            'received_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'source_ip' => '10.0.0.1',
            'hostname' => 'rtr-core-01',
            'severity' => 4,
            'protocol' => 'udp',
            'format' => 'rfc3164',
            'message' => 'Login failed',
            'raw' => 'raw',
            ...$overrides,
        ]);
    }

    private function bruteForceRule(array $overrides = []): AlertRule
    {
        return AlertRule::create([
            'name' => 'Brute force',
            'type' => 'event_threshold',
            'severity' => 'critical',
            'conditions' => ['activity' => 'logon_failed'],
            'group_by' => 'peer_ip',
            'threshold' => 3,
            'window_minutes' => 5,
            'cooldown_minutes' => 30,
            ...$overrides,
        ]);
    }

    private function engine(): AlertEngine
    {
        return app(AlertEngine::class);
    }

    public function test_a_grouped_threshold_rule_notifies_once_per_group_and_respects_the_cooldown(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->telegram();
        $this->bruteForceRule();

        foreach (range(1, 3) as $i) {
            $this->event(['activity' => 'logon_failed', 'peer_ip' => '203.0.113.9', 'actor' => 'admin']);
        }
        foreach (range(1, 2) as $i) {
            $this->event(['activity' => 'logon_failed', 'peer_ip' => '203.0.113.10']);
        }
        $this->event(['activity' => 'logon_failed', 'peer_ip' => '203.0.113.10', 'received_at' => now('UTC')->subMinutes(10)->format('Y-m-d H:i:s.u')]);
        $this->event(['activity' => 'link_down', 'peer_ip' => '203.0.113.9']);

        $this->assertSame(['fired' => 1, 'resolved' => 0], $this->engine()->run());

        $alert = Alert::firstOrFail();
        $this->assertSame('203.0.113.9', $alert->group_key);
        $this->assertSame('fired', $alert->status);
        $this->assertSame(3, $alert->count);
        $this->assertTrue($alert->notified);
        $this->assertNull($alert->notify_error);
        $this->assertStringContainsString('203.0.113.9', $alert->body);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/bot123:SECRET/sendMessage')
            && $request['chat_id'] === '-1001'
            && str_contains($request['text'], '203.0.113.9'));

        // Same incident again: silent during the cooldown.
        $this->assertSame(0, $this->engine()->run()['fired']);

        // A different attacker crossing the threshold is a new alert.
        $this->event(['activity' => 'logon_failed', 'peer_ip' => '203.0.113.10']);
        $this->assertSame(1, $this->engine()->run()['fired']);
        $this->assertSame(2, Alert::count());
    }

    public function test_an_ungrouped_rule_counts_all_matching_events(): void
    {
        Http::fake();
        $this->telegram();
        $this->bruteForceRule(['name' => 'Errors', 'conditions' => ['severity_max' => 3], 'group_by' => null, 'threshold' => 2]);

        $this->event(['severity' => 3]);
        $this->event(['severity' => 6]);
        $this->assertSame(0, $this->engine()->run()['fired']);

        $this->event(['severity' => 2]);
        $this->assertSame(1, $this->engine()->run()['fired']);
        $this->assertNull(Alert::firstOrFail()->group_key);
    }

    public function test_message_text_and_device_conditions_filter_events(): void
    {
        Http::fake();
        $this->telegram();
        $this->bruteForceRule(['conditions' => ['q' => '100%'], 'group_by' => null, 'threshold' => 1]);

        $this->event(['message' => 'cpu at 100% load']);
        $this->assertSame(1, $this->engine()->run()['fired']);
    }

    public function test_disabled_rules_do_nothing(): void
    {
        Http::fake();
        $this->telegram();
        $this->bruteForceRule(['enabled' => false, 'threshold' => 1]);
        $this->event(['activity' => 'logon_failed', 'peer_ip' => '203.0.113.9']);

        $this->assertSame(0, $this->engine()->run()['fired']);
        Http::assertNothingSent();
    }

    public function test_a_failed_delivery_is_recorded_without_leaking_the_bot_token(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 6: Could not resolve host for https://api.telegram.org/bot123:SECRET/sendMessage');
        });
        $this->telegram();
        $this->bruteForceRule(['threshold' => 1]);
        $this->event(['activity' => 'logon_failed', 'peer_ip' => '203.0.113.9']);

        $this->engine()->run();

        $alert = Alert::firstOrFail();
        $this->assertFalse($alert->notified);
        $this->assertStringContainsString('Ops Telegram', $alert->notify_error);
        $this->assertStringNotContainsString('SECRET', $alert->notify_error);
    }

    public function test_alerts_without_any_channel_explain_why_nobody_was_notified(): void
    {
        $this->bruteForceRule(['threshold' => 1]);
        $this->event(['activity' => 'logon_failed', 'peer_ip' => '203.0.113.9']);

        $this->engine()->run();

        $alert = Alert::firstOrFail();
        $this->assertFalse($alert->notified);
        $this->assertStringContainsString('No notification channel', $alert->notify_error);
    }

    public function test_a_rule_can_be_limited_to_specific_channels(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true]), 'hooks.example.test/*' => Http::response([])]);
        $this->telegram();
        $webhook = NotificationChannel::create(['name' => 'Hook', 'type' => 'webhook', 'config' => ['url' => 'https://hooks.example.test/beacon', 'secret' => 's3cret'], 'enabled' => true]);
        $this->bruteForceRule(['threshold' => 1, 'channel_ids' => [$webhook->id]]);
        $this->event(['activity' => 'logon_failed', 'peer_ip' => '203.0.113.9']);

        $this->engine()->run();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://hooks.example.test/beacon'
            && $request->hasHeader('X-Beacon-Secret', 's3cret')
            && $request['severity'] === 'critical'
            && $request['context']['group'] === '203.0.113.9');
    }

    public function test_email_channels_deliver_through_the_configured_mailer(): void
    {
        config(['mail.default' => 'array']);
        NotificationChannel::create(['name' => 'Mail', 'type' => 'email', 'config' => ['to' => ['ops@example.test']], 'enabled' => true]);
        $this->bruteForceRule(['threshold' => 1, 'name' => 'Mail rule']);
        $this->event(['activity' => 'logon_failed', 'peer_ip' => '203.0.113.9']);

        $this->engine()->run();

        $this->assertTrue(Alert::firstOrFail()->notified);
        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Mail rule', $messages[0]->getOriginalMessage()->getSubject());
    }

    public function test_device_offline_alert_fires_once_and_sends_a_recovery_message(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->telegram();
        AlertRule::create([
            'name' => 'Device offline', 'type' => 'device_offline', 'severity' => 'critical',
            'threshold' => 10, 'window_minutes' => 5, 'cooldown_minutes' => 30,
        ]);
        $device = Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Core Router',
            'hostname' => 'rtr-core-01',
            'platform' => 'Cisco IOS',
            'ip_address' => '10.10.0.1',
            'agent_token_hash' => hash('sha256', Str::random(32)),
            'last_seen_at' => now()->subMinutes(20),
        ]);

        // Offline for only 7 minutes: below the 10 minute threshold.
        $device->forceFill(['last_seen_at' => now()->subMinutes(7)])->save();
        $this->assertSame(0, $this->engine()->run()['fired']);

        $device->forceFill(['last_seen_at' => now()->subMinutes(20)])->save();
        $this->assertSame(1, $this->engine()->run()['fired']);

        $alert = Alert::firstOrFail();
        $this->assertSame('firing', $alert->status);
        $this->assertSame($device->id, $alert->device_id);
        $this->assertStringContainsString('rtr-core-01', $alert->title);
        $this->assertTrue($alert->notified);

        // Still offline: no repeat notification.
        $this->assertSame(['fired' => 0, 'resolved' => 0], $this->engine()->run());

        $device->forceFill(['last_seen_at' => now()])->save();
        $this->assertSame(['fired' => 0, 'resolved' => 1], $this->engine()->run());

        $this->assertSame('resolved', $alert->fresh()->status);
        $recovery = Alert::where('status', 'resolved')->where('title', 'like', '%دوباره آنلاین%')->firstOrFail();
        $this->assertTrue($recovery->notified);
        Http::assertSentCount(2);
    }

    public function test_disabled_or_online_devices_never_alert(): void
    {
        Http::fake();
        $this->telegram();
        AlertRule::create(['name' => 'Offline', 'type' => 'device_offline', 'severity' => 'warning', 'threshold' => 1, 'window_minutes' => 5, 'cooldown_minutes' => 30]);
        Device::create(['uuid' => (string) Str::uuid(), 'name' => 'Online', 'platform' => 'Linux', 'agent_token_hash' => 'x', 'last_seen_at' => now()]);
        Device::create(['uuid' => (string) Str::uuid(), 'name' => 'Retired', 'platform' => 'Linux', 'agent_token_hash' => 'y', 'last_seen_at' => now()->subDay(), 'disabled_at' => now()]);

        $this->assertSame(0, $this->engine()->run()['fired']);
        Http::assertNothingSent();
    }

    public function test_the_evaluate_command_runs(): void
    {
        $this->artisan('beacon:alerts-evaluate')->assertExitCode(0);
    }

    public function test_redact_hides_tokens_and_credentials_in_urls(): void
    {
        $message = 'failed for https://api.telegram.org/bot999:ABC/sendMessage via http://user:pass@proxy:8080 secret=s3cret';
        $clean = AlertEngine::redact($message, ['secret' => 's3cret']);

        $this->assertStringNotContainsString('999:ABC', $clean);
        $this->assertStringNotContainsString('user:pass', $clean);
        $this->assertStringNotContainsString('s3cret', $clean);
    }
}
