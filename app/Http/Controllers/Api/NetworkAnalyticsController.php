<?php

namespace App\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Network-wide view built from the structured fields agents attach to events:
 * who connected to which machine over Remote Desktop, who failed to sign in, and
 * which peers machines talk to.
 */
class NetworkAnalyticsController
{
    private const RDP_ACTIVITIES = ['rdp_auth', 'rdp_session', 'rdp_logon', 'rdp_failed', 'rdp_reconnect', 'rdp_disconnect', 'rdp_logoff'];

    private const SSH_ACTIVITIES = ['ssh_logon', 'ssh_failed', 'ssh_logoff', 'ssh_lockout'];

    private const FAILED_ACTIVITIES = ['logon_failed', 'rdp_failed', 'ssh_failed', 'sudo_failed', 'su_failed'];

    public function __invoke(Request $request): JsonResponse
    {
        $request->validate(['hours' => ['nullable', 'integer', 'between:1,720']]);
        $hours = (int) $request->query('hours', 24);
        $from = CarbonImmutable::now('UTC')->subHours($hours)->format('Y-m-d H:i:s.u');

        $rdpRows = DB::table('log_events')
            ->where('received_at', '>=', $from)
            ->whereIn('activity', self::RDP_ACTIVITIES)
            ->selectRaw('hostname, peer_ip, actor, activity, COUNT(*) as total, MAX(received_at) as last_at')
            ->groupBy('hostname', 'peer_ip', 'actor', 'activity')
            ->get();

        $rdp = [];
        foreach ($rdpRows as $row) {
            $key = implode('|', [$row->hostname, $row->peer_ip, $row->actor]);
            $rdp[$key] ??= [
                'host' => $row->hostname, 'source_ip' => $row->peer_ip, 'user' => $row->actor,
                'connections' => 0, 'failed' => 0, 'last_at' => null, 'by_activity' => [],
            ];
            $rdp[$key]['by_activity'][$row->activity] = (int) $row->total;
            if ($row->last_at > $rdp[$key]['last_at']) {
                $rdp[$key]['last_at'] = $row->last_at;
            }
        }

        // One connection raises several events (authentication, session, logon), so the
        // connection count is the highest of those counts, not their sum.
        foreach ($rdp as &$entry) {
            $by = $entry['by_activity'];
            $entry['connections'] = max($by['rdp_auth'] ?? 0, $by['rdp_session'] ?? 0, $by['rdp_logon'] ?? 0);
            $entry['failed'] = $by['rdp_failed'] ?? 0;
        }
        unset($entry);
        $rdp = array_values($rdp);
        usort($rdp, fn ($a, $b) => [$b['connections'] + $b['failed'], $b['last_at']] <=> [$a['connections'] + $a['failed'], $a['last_at']]);

        $ssh = DB::table('log_events')
            ->where('received_at', '>=', $from)
            ->whereIn('activity', self::SSH_ACTIVITIES)
            ->selectRaw('hostname, peer_ip, actor, activity, COUNT(*) as total, MAX(received_at) as last_at')
            ->groupBy('hostname', 'peer_ip', 'actor', 'activity')
            ->get()
            ->groupBy(fn ($r) => implode('|', [$r->hostname, $r->peer_ip, $r->actor]))
            ->map(function ($rows) {
                $first = $rows->first();
                $by = $rows->pluck('total', 'activity');

                return [
                    'host' => $first->hostname, 'source_ip' => $first->peer_ip, 'user' => $first->actor,
                    'connections' => (int) ($by['ssh_logon'] ?? 0), 'failed' => (int) ($by['ssh_failed'] ?? 0),
                    'last_at' => $rows->max('last_at'),
                ];
            })
            ->filter(fn ($r) => $r['connections'] + $r['failed'] > 0)
            ->sortByDesc(fn ($r) => [$r['connections'] + $r['failed'], $r['last_at']])
            ->values()
            ->take(100)
            ->all();

        $failed = DB::table('log_events')
            ->where('received_at', '>=', $from)
            ->whereIn('activity', self::FAILED_ACTIVITIES)
            ->selectRaw('hostname, peer_ip, actor, activity, COUNT(*) as total, MAX(received_at) as last_at')
            ->groupBy('hostname', 'peer_ip', 'actor', 'activity')
            ->orderByDesc('total')
            ->limit(50)
            ->get()
            ->map(fn ($r) => [
                'host' => $r->hostname, 'source_ip' => $r->peer_ip, 'user' => $r->actor, 'kind' => $r->activity,
                'attempts' => (int) $r->total, 'last_at' => $r->last_at,
            ])->all();

        $talkers = DB::table('log_events')
            ->where('received_at', '>=', $from)
            ->whereIn('activity', ['net_in', 'net_out'])
            ->selectRaw('hostname, activity, peer_ip, port, COUNT(*) as total, MAX(received_at) as last_at')
            ->groupBy('hostname', 'activity', 'peer_ip', 'port')
            ->orderByDesc('total')
            ->limit(100)
            ->get()
            ->map(fn ($r) => [
                'host' => $r->hostname, 'direction' => $r->activity === 'net_in' ? 'in' : 'out',
                'peer_ip' => $r->peer_ip, 'port' => $r->port, 'connections' => (int) $r->total, 'last_at' => $r->last_at,
            ])->all();

        $summary = [
            'rdp_connections' => array_sum(array_column($rdp, 'connections')),
            'rdp_failed' => array_sum(array_column($rdp, 'failed')),
            'ssh_connections' => array_sum(array_column($ssh, 'connections')),
            'ssh_failed' => array_sum(array_column($ssh, 'failed')),
            'failed_logons' => array_sum(array_column($failed, 'attempts')),
            'hosts' => DB::table('log_events')->where('received_at', '>=', $from)->whereNotNull('activity')->distinct()->count('hostname'),
            'total_events' => DB::table('log_events')->where('received_at', '>=', $from)->count(),
            'activity_events' => DB::table('log_events')->where('received_at', '>=', $from)->whereNotNull('activity')->count(),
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
}
