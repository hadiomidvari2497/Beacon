<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\NotificationChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesApiTokens;
use Tests\TestCase;

class AlertingApiTest extends TestCase
{
    use CreatesApiTokens, RefreshDatabase;

    private function telegramPayload(array $overrides = []): array
    {
        return [
            'name' => 'Ops',
            'type' => 'telegram',
            'config' => ['bot_token' => '123456:ABCDEF-secret-token', 'chat_id' => '-1001'],
            ...$overrides,
        ];
    }

    private function rulePayload(array $overrides = []): array
    {
        return [
            'name' => 'Brute force',
            'type' => 'event_threshold',
            'severity' => 'critical',
            'conditions' => ['activity' => 'logon_failed', 'unknown_key' => 'dropped'],
            'group_by' => 'peer_ip',
            'threshold' => 10,
            'window_minutes' => 5,
            'cooldown_minutes' => 30,
            ...$overrides,
        ];
    }

    public function test_only_admins_manage_channels_and_secrets_are_masked(): void
    {
        $this->postJson('/api/notification-channels', $this->telegramPayload())->assertUnauthorized();
        $this->withToken($this->tokenFor('operator'))->getJson('/api/notification-channels')->assertForbidden();
        $this->withToken($this->tokenFor('viewer'))->postJson('/api/notification-channels', $this->telegramPayload())->assertForbidden();

        $admin = $this->tokenFor('admin');
        $this->withToken($admin)->postJson('/api/notification-channels', $this->telegramPayload())
            ->assertCreated()
            ->assertJsonPath('data.config.bot_token', '••••oken')
            ->assertJsonPath('data.config.chat_id', '-1001');

        $this->withToken($admin)->getJson('/api/notification-channels')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.config.bot_token', '••••oken');

        $this->assertSame('123456:ABCDEF-secret-token', NotificationChannel::firstOrFail()->config['bot_token']);
    }

    public function test_channel_validation_per_type(): void
    {
        $admin = $this->tokenFor('admin');

        $this->withToken($admin)->postJson('/api/notification-channels', $this->telegramPayload(['config' => ['bot_token' => 'x']]))->assertStatus(422);
        $this->withToken($admin)->postJson('/api/notification-channels', ['name' => 'Hook', 'type' => 'webhook', 'config' => ['url' => 'ftp://example.test']])->assertStatus(422);
        $this->withToken($admin)->postJson('/api/notification-channels', ['name' => 'Mail', 'type' => 'email', 'config' => ['to' => ['not-an-email']]])->assertStatus(422);
        $this->withToken($admin)->postJson('/api/notification-channels', ['name' => 'Odd', 'type' => 'pager', 'config' => []])->assertStatus(422);

        $this->withToken($admin)->postJson('/api/notification-channels', ['name' => 'Mail', 'type' => 'email', 'config' => ['to' => ['ops@example.test']]])
            ->assertCreated()->assertJsonPath('data.config.to.0', 'ops@example.test');
    }

    public function test_updating_a_channel_keeps_the_stored_secret_when_it_is_blank_or_masked(): void
    {
        $admin = $this->tokenFor('admin');
        $id = $this->withToken($admin)->postJson('/api/notification-channels', $this->telegramPayload())->json('data.id');

        // The channel type cannot be changed after creation.
        $this->withToken($admin)->putJson('/api/notification-channels/'.$id, $this->telegramPayload([
            'name' => 'Renamed',
            'type' => 'email',
            'config' => ['to' => ['ops@example.test']],
        ]))->assertStatus(422);

        $payload = $this->telegramPayload(['name' => 'Renamed', 'config' => ['bot_token' => '', 'chat_id' => '-2002', 'api_base' => 'https://tapi.bale.ai']]);
        unset($payload['type']);
        $this->withToken($admin)->putJson('/api/notification-channels/'.$id, $payload)
            ->assertOk()->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.config.chat_id', '-2002');

        $stored = NotificationChannel::findOrFail($id)->config;
        $this->assertSame('123456:ABCDEF-secret-token', $stored['bot_token']);
        $this->assertSame('https://tapi.bale.ai', $stored['api_base']);

        $this->withToken($admin)->deleteJson('/api/notification-channels/'.$id)->assertNoContent();
        $this->assertSame(0, NotificationChannel::count());
    }

    public function test_the_test_endpoint_reports_success_and_failure(): void
    {
        $admin = $this->tokenFor('admin');
        $id = $this->withToken($admin)->postJson('/api/notification-channels', $this->telegramPayload())->json('data.id');

        // First call succeeds, the second one is rejected by the API.
        Http::fake(['api.telegram.org/*' => Http::sequence()->push(['ok' => true])->push('Unauthorized', 401)]);

        $this->withToken($admin)->postJson('/api/notification-channels/'.$id.'/test')->assertOk()->assertJsonPath('ok', true);
        $this->withToken($admin)->postJson('/api/notification-channels/'.$id.'/test')
            ->assertStatus(422)->assertJsonPath('ok', false);
    }

    public function test_operators_manage_rules_and_input_is_validated_and_sanitized(): void
    {
        $this->postJson('/api/alert-rules', $this->rulePayload())->assertUnauthorized();
        $this->withToken($this->tokenFor('viewer'))->postJson('/api/alert-rules', $this->rulePayload())->assertForbidden();

        $operator = $this->tokenFor('operator');
        $created = $this->withToken($operator)->postJson('/api/alert-rules', $this->rulePayload())
            ->assertCreated()->assertJsonPath('data.group_by', 'peer_ip');

        $this->assertSame(['activity' => 'logon_failed'], AlertRule::firstOrFail()->conditions);

        $this->withToken($operator)->postJson('/api/alert-rules', $this->rulePayload(['threshold' => 0]))->assertStatus(422);
        $this->withToken($operator)->postJson('/api/alert-rules', $this->rulePayload(['group_by' => 'password']))->assertStatus(422);
        $this->withToken($operator)->postJson('/api/alert-rules', $this->rulePayload(['type' => 'sql']))->assertStatus(422);
        $this->withToken($operator)->postJson('/api/alert-rules', $this->rulePayload(['channel_ids' => [999]]))->assertStatus(422);

        $id = $created->json('data.id');
        $this->withToken($operator)->putJson('/api/alert-rules/'.$id, $this->rulePayload(['name' => 'Renamed', 'enabled' => false]))
            ->assertOk()->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.enabled', false);

        $this->withToken($operator)->getJson('/api/alert-rules')->assertOk()->assertJsonCount(1, 'data');
        $this->withToken($operator)->deleteJson('/api/alert-rules/'.$id)->assertNoContent();
    }

    public function test_viewers_can_read_the_alert_history(): void
    {
        foreach ([['fired', 'a'], ['firing', 'b'], ['resolved', 'c']] as [$status, $key]) {
            Alert::create([
                'rule_name' => 'Rule '.$key, 'severity' => 'warning', 'status' => $status, 'group_key' => $key,
                'title' => 'Title '.$key, 'body' => 'Body', 'count' => 1, 'fired_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }

        $this->getJson('/api/alerts')->assertUnauthorized();

        $viewer = $this->tokenFor('viewer');
        $this->withToken($viewer)->getJson('/api/alerts')
            ->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.open', 1)->assertJsonPath('meta.total', 3);

        $this->withToken($viewer)->getJson('/api/alerts?status=firing')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.group_key', 'b');

        $this->withToken($viewer)->getJson('/api/alerts?status=bogus')->assertStatus(422);
    }
}
