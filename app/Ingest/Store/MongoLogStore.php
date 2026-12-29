<?php

namespace App\\Ingest\\Store;

use App\\Models\\MongoLogEvent;
use DateTimeInterface;
use Illuminate\\Contracts\\Pagination\\CursorPaginator;
use MongoDB\\BSON\\Regex;

final class MongoLogStore implements LogStore
{
    public function insert(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            MongoLogEvent::query()->insert($chunk);
        }
    }

    public function search(array $filters, int $perPage): CursorPaginator
    {
        $query = MongoLogEvent::query();

        foreach (['device_id', 'hostname', 'source_ip', 'activity', 'actor', 'peer_ip'] as $field) {
            if (($filters[$field] ?? null) !== null) {
                $query->where($field, $filters[$field]);
            }
        }

        if (($filters['severity_max'] ?? null) !== null) {
            $query->where('severity', '<=', (int) $filters['severity_max']);
        }
        if (($filters['from'] ?? null) !== null) {
            $query->where('received_at', '>=', $filters['from']);
        }
        if (($filters['to'] ?? null) !== null) {
            $query->where('received_at', '<=', $filters['to']);
        }

        foreach (['src_ip' => 'srcip', 'dst_ip' => 'dstip', 'src_port' => 'srcport', 'dst_port' => 'dstport', 'action' => 'action', 'policy_id' => 'policyid'] as $filter => $field) {
            if (($filters[$filter] ?? null) !== null && $filters[$filter] !== '') {
                $value = in_array($filter, ['src_port', 'dst_port', 'policy_id'], true)
                    ? (int) $filters[$filter]
                    : (string) $filters[$filter];
                $query->where('vendor_data.'.$field, $value);
            }
        }

        if (($filters['q'] ?? null) !== null && $filters['q'] !== '') {
            $query->where('message', 'regex', new Regex(preg_quote((string) $filters['q']), 'i'));
        }

        return $query->orderByDesc('received_at')->orderByDesc('_id')->cursorPaginate($perPage);
    }

    public function prune(DateTimeInterface $before, int $chunkSize = 10000): int
    {
        $deleted = 0;

        do {
            $ids = MongoLogEvent::query()
                ->where('received_at', '<', $before)
                ->orderBy('_id')
                ->limit($chunkSize)
                ->pluck('_id')
                ->all();

            $count = count($ids);
            if ($count > 0) {
                $deleted += MongoLogEvent::query()->whereIn('_id', $ids)->delete();
            }
        } while ($count === $chunkSize);

        return $deleted;
    }
}