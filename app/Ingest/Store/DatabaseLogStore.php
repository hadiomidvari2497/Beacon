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

        if (($filters['hostname'] ?? null) !== null) {
            $query->where('hostname', $filters['hostname']);
        }

        if (($filters['source_ip'] ?? null) !== null) {
            $query->where('source_ip', $filters['source_ip']);
        }

        foreach (['activity', 'actor', 'peer_ip'] as $column) {
            if (($filters[$column] ?? null) !== null) {
                $query->where($column, $filters[$column]);
            }
        }

        // FortiGate fields are stored in vendor_data JSON. JSON path predicates
        // keep filtering in SQL and work with the MySQL production database.
        foreach (['src_ip' => 'srcip', 'dst_ip' => 'dstip', 'src_port' => 'srcport', 'dst_port' => 'dstport', 'action' => 'action', 'policy_id' => 'policyid'] as $filter => $field) {
            if (($filters[$filter] ?? null) !== null && $filters[$filter] !== '') {
                $value = in_array($filter, ['src_port', 'dst_port', 'policy_id'], true)
                    ? (int) $filters[$filter]
                    : (string) $filters[$filter];
                $query->where('vendor_data->'.$field, $value);
            }
        }

        if (($filters['q'] ?? null) !== null && $filters['q'] !== '') {
            // "!" is the escape character because it behaves the same on MySQL and SQLite.
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']);
            $query->whereRaw("message like ? escape '!' ", ['%'.$escaped.'%']);
        }

        return $query
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage);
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
