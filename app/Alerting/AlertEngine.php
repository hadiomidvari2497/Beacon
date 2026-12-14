<?php

namespace App\Alerting;

use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Device;
use App\Models\NotificationChannel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/**
 * Evaluates alert rules and delivers notifications. Run every minute by the scheduler.
 *
 *  - event_threshold: N matching events inside a time window, optionally grouped by
 *    peer_ip / actor / hostname, with a cooldown so one incident is reported once.
 *  - device_offline: a device has been offline for N minutes; a recovery message
 *    is sent when it comes back.
 */
final class AlertEngine
{
    private const MAX_NEW_PER_RUN = 20;

    private const ICONS = ['critical' => '🚨', 'warning' => '⚠️', 'info' => 'ℹ️'];

    public function __construct(private readonly Notifier $notifier) {}

    /**
     * @return array{fired: int, resolved: int}
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $fired = 0;

        foreach (AlertRule::query()->where('enabled', true)->orderBy('id')->get() as $rule) {
            $room = self::MAX_NEW_PER_RUN - $fired;
            if ($room <= 0) {
                break;
            }

            $fired += match ($rule->type) {
                'event_threshold' => $this->eventThreshold($rule, $now, $room),
                'device_offline' => $this->deviceOffline($rule, $now, $room),
                default => 0,
            };
        }

        return ['fired' => $fired, 'resolved' => $this->resolveRecovered($now)];
    }

    private function eventThreshold(AlertRule $rule, CarbonImmutable $now, int $room): int
    {
        $since = $now->subMinutes(max(1, $rule->window_minutes))->format('Y-m-d H:i:s.u');
        $base = DB::table('log_events')->where('received_at', '>=', $since);
        $conditions = $rule->conditions ?? [];

        if (! empty($conditions['activity'])) {
            $base->where('activity', $conditions['activity']);
        }
        if (isset($conditions['severity_max']) && $conditions['severity_max'] !== '') {
            $base->where('severity', '<=', (int) $conditions['severity_max']);
        }
        if (! empty($conditions['device_id'])) {
            $base->where('device_id', (int) $conditions['device_id']);
        }
        if (! empty($conditions['hostname'])) {
            $base->where('hostname', $conditions['hostname']);
        }
        if (! empty($conditions['q'])) {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $conditions['q']);
            $base->whereRaw("message like ? escape '!'", ['%'.$escaped.'%']);
        }

        $column = in_array($rule->group_by, AlertRule::GROUP_BY, true) ? $rule->group_by : null;
        $threshold = max(1, $rule->threshold);

        if ($column !== null) {
            $groups = (clone $base)
                ->whereNotNull($column)
                ->where($column, '!=', '')
                ->selectRaw($column.' as gkey, COUNT(*) as total, MAX(id) as last_id')
                ->groupBy($column)
                ->havingRaw('COUNT(*) >= ?', [$threshold])
                ->orderByDesc('total')
                ->limit(50)
                ->get();
        } else {
            $total = (clone $base)->count();
            $groups = $total >= $threshold
                ? collect([(object) ['gkey' => null, 'total' => $total, 'last_id' => (clone $base)->max('id')]])
                : collect();
        }

        $created = 0;
        foreach ($groups as $group) {
            if ($created >= $room) {
                break;
            }

            $key = $group->gkey === null ? null : (string) $group->gkey;
            $recent = Alert::query()
                ->where('alert_rule_id', $rule->id)
                ->where('group_key', $key)
                ->where('fired_at', '>=', $now->subMinutes(max(0, $rule->cooldown_minutes))->format('Y-m-d H:i:s.u'))
                ->exists();
            if ($recent) {
                continue;
            }

            $this->fireEventAlert($rule, $group, $key, $now);
            $created++;
        }

        return $created;
    }

    private function fireEventAlert(AlertRule $rule, stdClass $group, ?string $key, CarbonImmutable $now): void
    {
        $last = DB::table('log_events')->where('id', $group->last_id)->first(['message', 'hostname', 'device_id', 'source_ip']);
        $labels = ['peer_ip' => 'آدرس مقابل', 'actor' => 'کاربر / رابط', 'hostname' => 'میزبان', 'source_ip' => 'آدرس فرستنده'];

        $lines = [
            sprintf('%d رویداد در %d دقیقه‌ی گذشته (آستانه: %d)', $group->total, $rule->window_minutes, $rule->threshold),
        ];
        if ($key !== null) {
            $lines[] = ($labels[$rule->group_by] ?? 'گروه').': '.self::iso($key);
        }
        if ($last !== null && ! empty($last->hostname)) {
            $lines[] = 'تجهیز: '.self::iso((string) $last->hostname);
        }
        if ($last !== null && ! empty($last->message)) {
            $lines[] = 'آخرین پیام: '.self::iso(mb_strimwidth((string) $last->message, 0, 300, '…', 'UTF-8'));
        }
        $lines[] = 'زمان: '.$now->format('Y-m-d H:i:s').' UTC';

        $alert = Alert::create([
            'alert_rule_id' => $rule->id,
            'rule_name' => $rule->name,
            'severity' => $rule->severity,
            'status' => 'fired',
            'group_key' => $key,
            'title' => (self::ICONS[$rule->severity] ?? '').' '.$rule->name,
            'body' => implode("\n", $lines),
            'count' => (int) $group->total,
            'device_id' => $last->device_id ?? null,
            'context' => array_filter(['group_by' => $rule->group_by, 'group' => $key, 'window_minutes' => $rule->window_minutes]),
            'fired_at' => $now->format('Y-m-d H:i:s.u'),
        ]);

        $this->notify($alert, $rule->channel_ids ?? []);
    }

    private function deviceOffline(AlertRule $rule, CarbonImmutable $now, int $room): int
    {
        $minutes = max(1, $rule->threshold);
        $query = Device::query()->whereNull('disabled_at')->where('enrollment_status', 'approved');
        $deviceId = ($rule->conditions ?? [])['device_id'] ?? null;
        if (! empty($deviceId)) {
            $query->where('id', (int) $deviceId);
        }

        $created = 0;
        foreach ($query->get() as $device) {
            if ($created >= $room) {
                break;
            }
            if ($device->status !== 'offline') {
                continue;
            }

            $lastGood = $device->availability_method === 'icmp' ? $device->last_probe_success_at : $device->last_seen_at;
            if ($lastGood === null || $lastGood->greaterThan($now->subMinutes($minutes))) {
                continue;
            }

            $open = Alert::query()
                ->where('alert_rule_id', $rule->id)
                ->where('group_key', $device->uuid)
                ->where('status', 'firing')
                ->exists();
            if ($open) {
                continue;
            }

            $name = $device->hostname ?: $device->name;
            $alert = Alert::create([
                'alert_rule_id' => $rule->id,
                'rule_name' => $rule->name,
                'severity' => $rule->severity,
                'status' => 'firing',
                'group_key' => $device->uuid,
                'title' => (self::ICONS[$rule->severity] ?? '').' '.self::iso($name).' آفلاین شد',
                'body' => implode("\n", [
                    sprintf('تجهیز «%s»%s بیش از %d دقیقه است پاسخ نمی‌دهد.', self::iso($name), $device->ip_address ? ' ('.self::iso($device->ip_address).')' : '', $minutes),
                    'آخرین ارتباط موفق: '.$lastGood->utc()->format('Y-m-d H:i:s').' UTC',
                    'روش پایش: '.($device->availability_method === 'icmp' ? 'پینگ (ICMP)' : 'Agent / رویداد'),
                ]),
                'count' => 1,
                'device_id' => $device->id,
                'context' => ['device' => $device->uuid, 'offline_minutes' => (int) $lastGood->diffInMinutes($now, true)],
                'fired_at' => $now->format('Y-m-d H:i:s.u'),
            ]);

            $this->notify($alert, $rule->channel_ids ?? []);
            $created++;
        }

        return $created;
    }

    private function resolveRecovered(CarbonImmutable $now): int
    {
        $resolved = 0;

        foreach (Alert::query()->where('status', 'firing')->get() as $alert) {
            $device = $alert->device_id ? Device::query()->find($alert->device_id) : null;
            $gone = $device === null || $device->disabled_at !== null || $device->enrollment_status !== 'approved';

            if (! $gone && $device->status !== 'online') {
                continue;
            }

            $alert->forceFill(['status' => 'resolved', 'resolved_at' => $now->format('Y-m-d H:i:s.u')])->save();
            $resolved++;

            if ($gone) {
                continue;
            }

            $name = $device->hostname ?: $device->name;
            $minutes = (int) $alert->fired_at->diffInMinutes($now, true);
            $recovery = Alert::create([
                'alert_rule_id' => $alert->alert_rule_id,
                'rule_name' => $alert->rule_name,
                'severity' => 'info',
                'status' => 'resolved',
                'group_key' => $alert->group_key,
                'title' => '✅ '.self::iso($name).' دوباره آنلاین شد',
                'body' => sprintf("تجهیز «%s» به حالت عادی برگشت.\nمدت قطعی (از زمان هشدار): حدود %d دقیقه", self::iso($name), $minutes),
                'count' => 1,
                'device_id' => $device->id,
                'fired_at' => $now->format('Y-m-d H:i:s.u'),
                'resolved_at' => $now->format('Y-m-d H:i:s.u'),
            ]);

            $rule = $alert->alert_rule_id ? AlertRule::query()->find($alert->alert_rule_id) : null;
            $this->notify($recovery, $rule?->channel_ids ?? []);
        }

        return $resolved;
    }

    /**
     * @param  array<int, int|string>  $channelIds
     */
    private function notify(Alert $alert, array $channelIds): void
    {
        $channels = NotificationChannel::query()
            ->where('enabled', true)
            ->when($channelIds !== [], fn ($query) => $query->whereIn('id', $channelIds))
            ->get();

        if ($channels->isEmpty()) {
            $alert->forceFill(['notified' => false, 'notify_error' => 'No notification channel is configured for this rule.'])->save();

            return;
        }

        $delivered = false;
        $errors = [];

        foreach ($channels as $channel) {
            try {
                $this->notifier->send($channel, $alert->title, $alert->body, $alert->severity, [
                    'alert_id' => $alert->id,
                    'rule' => $alert->rule_name,
                    'status' => $alert->status,
                    'group' => $alert->group_key,
                    'count' => $alert->count,
                ]);
                $delivered = true;
            } catch (Throwable $e) {
                $message = self::redact($e->getMessage(), $channel->config ?? []);
                $errors[] = $channel->name.': '.mb_strimwidth($message, 0, 240, '…', 'UTF-8');
                Log::warning('Alert notification failed', ['channel' => $channel->id, 'error' => $message]);
            }
        }

        $alert->forceFill([
            'notified' => $delivered,
            'notify_error' => $errors === [] ? null : implode("\n", $errors),
        ])->save();
    }

    /**
     * Isolates left-to-right text (names, IPs, log lines) so it does not scramble Persian sentences.
     */
    private static function iso(string $value): string
    {
        return "\u{2068}".$value."\u{2069}";
    }

    /**
     * Error messages can contain request URLs (Telegram puts the bot token in the path).
     *
     * @param  array<string, mixed>  $config
     */
    public static function redact(string $message, array $config): string
    {
        $message = preg_replace('#/bot[^/\s]+/#', '/bot***/', $message) ?? $message;

        foreach (['bot_token', 'secret'] as $key) {
            if (! empty($config[$key])) {
                $message = str_replace((string) $config[$key], '***', $message);
            }
        }

        return (string) preg_replace('#://[^/\s@]+:[^/\s@]+@#', '://***@', $message);
    }
}
