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
