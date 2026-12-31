<?php

namespace App\Ingest\Store;

use App\Models\LogEvent;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;

final class DatabaseLogStore implements LogStore
{
    public function insert(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('log_events')->insert($chunk);
        }
    }

    public function search(array $filters, int $perPage): CursorPaginator
    {
        $query = LogEvent::query()->with('device:id,uuid,name');

        if (($filters['device_id'] ?? null) !== null) {
            $query->where('device_id', $filters['device_id']);
        }

        if (($filters['severity_max'] ?? null) !== null) {
            $query->where('severity', '<=', $filters['severity_max']);
        }

        if (($filters['from'] ?? null) !== null) {
            $query->where('received_at', '>=', $filters['from']);
        }

        if (($filters['to'] ?? null) !== null) {
            $query->where('received_at', '<=', $filters['to']);
        }

        foreach (['hostname', 'source_ip', 'activity', 'actor', 'peer_ip'] as $column) {
            if (($filters[$column] ?? null) !== null) {
                $query->where($column, $filters[$column]);
            }
        }

        foreach (['src_ip' => 'srcip', 'dst_ip' => 'dstip', 'src_port' => 'srcport', 'dst_port' => 'dstport', 'action' => 'action', 'policy_id' => 'policyid'] as $filter => $field) {
            if (($filters[$filter] ?? null) !== null && $filters[$filter] !== '') {
                $value = in_array($filter, ['src_port', 'dst_port', 'policy_id'], true)
                    ? (int) $filters[$filter]
                    : (string) $filters[$filter];
                $query->where('vendor_data->'.$field, $value);
            }
        }

        if (($filters['feed'] ?? null) === 'network') {
            $query->whereNotNull('activity')->whereNotIn('activity', ServiceFilter::NOT_NETWORK);
        }
        if (($filters['service'] ?? null) !== null) {
            ServiceFilter::apply($query, $filters['service']);
        }

        if (($filters['q'] ?? null) !== null && $filters['q'] !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']);
            $query->whereRaw("message like ? escape '!'", ['%'.$escaped.'%']);
        }

        return $query->orderByDesc('received_at')->orderByDesc('id')->cursorPaginate($perPage);
    }

    public function find(string $id): ?object
    {
        if (! ctype_digit($id)) {
            return null;
        }

        return LogEvent::query()->with('device:id,uuid,name')->find((int) $id);
    }

    public function thresholdGroups(array $conditions, DateTimeInterface $since, ?string $groupBy, int $threshold): array
    {
        $query = DB::table('log_events')->where('received_at', '>=', $since);

        foreach (['activity', 'hostname'] as $field) {
            if (! empty($conditions[$field])) {
                $query->where($field, $conditions[$field]);
            }
        }
        if (isset($conditions['severity_max']) && $conditions['severity_max'] !== '') {
            $query->where('severity', '<=', (int) $conditions['severity_max']);
        }
        if (! empty($conditions['device_id'])) {
            $query->where('device_id', (int) $conditions['device_id']);
        }
        if (! empty($conditions['q'])) {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $conditions['q']);
            $query->whereRaw("message like ? escape '!'", ['%'.$escaped.'%']);
        }

        if ($groupBy !== null) {
            return $query->whereNotNull($groupBy)
                ->where($groupBy, '!=', '')
                ->selectRaw($groupBy.' as gkey, COUNT(*) as total, MAX(id) as last_id')
                ->groupBy($groupBy)
                ->havingRaw('COUNT(*) >= ?', [$threshold])
                ->orderByDesc('total')
                ->limit(50)
                ->get()
                ->all();
        }

        $total = (clone $query)->count();

        return $total >= $threshold
            ? [(object) ['gkey' => null, 'total' => $total, 'last_id' => (clone $query)->max('id')]]
            : [];
    }

    public function networkActivityRows(DateTimeInterface $since): array
    {
        return DB::table('log_events')
            ->where('received_at', '>=', $since)
            ->whereIn('activity', ['rdp_auth', 'rdp_connect', 'rdp_session', 'rdp_logon', 'rdp_failed', 'rdp_reconnect', 'rdp_disconnect', 'rdp_logoff', 'ssh_logon', 'ssh_failed', 'ssh_logoff', 'ssh_lockout', 'logon_failed', 'sudo_failed', 'su_failed', 'radius_reject', 'sip_auth_failed', 'logon_ok', 'logoff', 'net_in', 'net_out'])
            ->selectRaw('hostname, peer_ip, actor, activity, port, COUNT(*) as total, MAX(received_at) as last_at')
            ->groupBy('hostname', 'peer_ip', 'actor', 'activity', 'port')
            ->get()
            ->all();
    }

    public function networkSummary(DateTimeInterface $since): array
    {
        $base = DB::table('log_events')->where('received_at', '>=', $since);

        return [
            'hosts' => (clone $base)->whereNotNull('activity')->distinct()->count('hostname'),
            'total_events' => (clone $base)->count(),
            'activity_events' => (clone $base)->whereNotNull('activity')->count(),
        ];
    }

    public function prune(DateTimeInterface $before, int $chunkSize = 10000): int
    {
        $deleted = 0;

        do {
            $count = DB::table('log_events')
                ->where('received_at', '<', $before)
                ->orderBy('id')
                ->limit($chunkSize)
                ->delete();

            $deleted += $count;
        } while ($count >= $chunkSize);

        return $deleted;
    }
}
