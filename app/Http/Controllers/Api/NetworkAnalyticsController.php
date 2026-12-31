<?php

namespace App\Http\Controllers\Api;

use App\Ingest\Store\LogStore;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MongoDB\BSON\UTCDateTime;

class NetworkAnalyticsController
{
    private const RDP_ACTIVITIES = ['rdp_auth', 'rdp_session', 'rdp_logon', 'rdp_failed', 'rdp_reconnect', 'rdp_disconnect', 'rdp_logoff'];

    private const SSH_ACTIVITIES = ['ssh_logon', 'ssh_failed', 'ssh_logoff', 'ssh_lockout'];

    private const FAILED_ACTIVITIES = ['logon_failed', 'rdp_failed', 'ssh_failed', 'sudo_failed', 'su_failed', 'radius_reject', 'sip_auth_failed'];

    /** A generic failed sign-in is named after the management service it targeted. */
    private const PORT_KINDS = [21 => 'ftp_failed', 23 => 'telnet_failed', 80 => 'web_failed', 443 => 'web_failed', 8291 => 'winbox_failed', 8728 => 'api_failed', 8729 => 'api_failed'];

    public function __invoke(Request $request, LogStore $store): JsonResponse
    {
        $request->validate(['hours' => ['nullable', 'integer', 'between:1,720']]);
        $hours = (int) $request->query('hours', 24);
        $from = CarbonImmutable::now('UTC')->subHours($hours);
        $rows = $store->networkActivityRows($from);

        $rdp = [];
        $ssh = [];
        $failed = [];
        $talkers = [];

        foreach ($rows as $row) {
            $host = $row->hostname;
            $peer = $row->peer_ip;
            $actor = $row->actor;
            $activity = $row->activity;
            $total = (int) $row->total;
            $lastAt = self::dateString($row->last_at);
            // Syslog devices and servers report a generic sign-in; port 22 makes it an SSH one.
            if ((int) $row->port === 22) {
                $activity = ['logon_ok' => 'ssh_logon', 'logon_failed' => 'ssh_failed', 'logoff' => 'ssh_logoff'][$activity] ?? $activity;
            }
            $key = json_encode([$host, $peer, $actor], JSON_THROW_ON_ERROR);

            if (in_array($activity, self::RDP_ACTIVITIES, true)) {
                $rdp[$key] ??= [
                    'host' => $host, 'source_ip' => $peer, 'user' => $actor,
                    'connections' => 0, 'failed' => 0, 'last_at' => null, 'by_activity' => [],
                ];
                $rdp[$key]['by_activity'][$activity] = ($rdp[$key]['by_activity'][$activity] ?? 0) + $total;
                $rdp[$key]['last_at'] = self::later($rdp[$key]['last_at'], $lastAt);
            }

            if (in_array($activity, self::SSH_ACTIVITIES, true)) {
                $ssh[$key] ??= [
                    'host' => $host, 'source_ip' => $peer, 'user' => $actor,
                    'connections' => 0, 'failed' => 0, 'last_at' => null,
                ];
                if ($activity === 'ssh_logon') {
                    $ssh[$key]['connections'] += $total;
                }
                if ($activity === 'ssh_failed') {
                    $ssh[$key]['failed'] += $total;
                }
                $ssh[$key]['last_at'] = self::later($ssh[$key]['last_at'], $lastAt);
            }

            if (in_array($activity, self::FAILED_ACTIVITIES, true)) {
                $kind = $activity;
                if ($activity === 'logon_failed') {
                    $kind = self::PORT_KINDS[(int) $row->port] ?? ($peer ? 'remote_failed' : 'logon_failed');
                }
                $failedKey = json_encode([$host, $peer, $actor, $kind], JSON_THROW_ON_ERROR);
                $failed[$failedKey] ??= [
                    'host' => $host, 'source_ip' => $peer, 'user' => $actor,
                    'kind' => $kind, 'attempts' => 0, 'last_at' => null,
                ];
                $failed[$failedKey]['attempts'] += $total;
                $failed[$failedKey]['last_at'] = self::later($failed[$failedKey]['last_at'], $lastAt);
            }

            if (in_array($activity, ['net_in', 'net_out'], true)) {
                $talkers[] = [
                    'host' => $host,
                    'direction' => $activity === 'net_in' ? 'in' : 'out',
                    'peer_ip' => $peer,
                    'port' => $row->port,
                    'connections' => $total,
                    'last_at' => $lastAt,
                ];
            }
        }

        foreach ($rdp as &$entry) {
            $by = $entry['by_activity'];
            $entry['connections'] = max($by['rdp_auth'] ?? 0, $by['rdp_session'] ?? 0, $by['rdp_logon'] ?? 0);
            $entry['failed'] = $by['rdp_failed'] ?? 0;
            unset($entry['by_activity']);
        }
        unset($entry);

        $rdp = array_values($rdp);
        usort($rdp, fn ($a, $b) => [$b['connections'] + $b['failed'], $b['last_at']] <=> [$a['connections'] + $a['failed'], $a['last_at']]);

        $ssh = array_values(array_filter($ssh, fn ($row) => $row['connections'] + $row['failed'] > 0));
        usort($ssh, fn ($a, $b) => [$b['connections'] + $b['failed'], $b['last_at']] <=> [$a['connections'] + $a['failed'], $a['last_at']]);
        $ssh = array_slice($ssh, 0, 100);

        $failed = array_values($failed);
        usort($failed, fn ($a, $b) => $b['attempts'] <=> $a['attempts']);
        $failed = array_slice($failed, 0, 50);

        usort($talkers, fn ($a, $b) => $b['connections'] <=> $a['connections']);
        $talkers = array_slice($talkers, 0, 100);

        $summary = $store->networkSummary($from);
        $summary += [
            'rdp_connections' => array_sum(array_column($rdp, 'connections')),
            'rdp_failed' => array_sum(array_column($rdp, 'failed')),
            'ssh_connections' => array_sum(array_column($ssh, 'connections')),
            'ssh_failed' => array_sum(array_column($ssh, 'failed')),
            'failed_logons' => array_sum(array_column($failed, 'attempts')),
        ];

        return response()->json([
            'data' => [
                'hours' => $hours,
                'summary' => $summary,
                'rdp' => array_slice($rdp, 0, 100),
                'ssh' => $ssh,
                'failed_logons' => $failed,
                'talkers' => $talkers,
            ],
        ]);
    }

    private static function dateString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof UTCDateTime) {
            return $value->toDateTime()->format('Y-m-d H:i:s.u');
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s.u');
        }

        return (string) $value;
    }

    private static function later(?string $current, ?string $candidate): ?string
    {
        if ($candidate === null) {
            return $current;
        }
        if ($current === null || $candidate > $current) {
            return $candidate;
        }

        return $current;
    }
}
