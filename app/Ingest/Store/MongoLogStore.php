<?php

namespace App\Ingest\Store;

use App\Models\MongoLogEvent;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use MongoDB\BSON\Regex;
use MongoDB\BSON\UTCDateTime;

final class MongoLogStore implements LogStore
{
    public function insert(array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $documents = array_map(function (array $row): array {
                foreach (['received_at', 'occurred_at'] as $field) {
                    if (($row[$field] ?? null) !== null && ! $row[$field] instanceof UTCDateTime) {
                        $date = $row[$field] instanceof DateTimeInterface
                            ? DateTimeImmutable::createFromInterface($row[$field])
                            : new DateTimeImmutable((string) $row[$field], new \DateTimeZone('UTC'));
                        $row[$field] = new UTCDateTime($date->getTimestamp() * 1000 + (int) $date->format('v'));
                    }
                }

                if (isset($row['vendor_data']) && is_string($row['vendor_data'])) {
                    $row['vendor_data'] = json_decode($row['vendor_data'], true, 512, JSON_THROW_ON_ERROR);
                }

                return $row;
            }, $chunk);

            MongoLogEvent::query()->insert($documents);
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

        if (($filters['feed'] ?? null) === 'network') {
            $query->whereNotNull('activity')->whereNotIn('activity', ServiceFilter::NOT_NETWORK);
        }
        if (($filters['service'] ?? null) !== null) {
            ServiceFilter::apply($query, $filters['service']);
        }

        if (($filters['q'] ?? null) !== null && $filters['q'] !== '') {
            $query->where('message', 'regex', new Regex(preg_quote((string) $filters['q']), 'i'));
        }

        return $query->orderByDesc('received_at')->orderByDesc('_id')->cursorPaginate($perPage);
    }

    public function find(string $id): ?object
    {
        try {
            return MongoLogEvent::query()->find($id);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public function thresholdGroups(array $conditions, DateTimeInterface $since, ?string $groupBy, int $threshold): array
    {
        $match = ['received_at' => ['$gte' => new UTCDateTime($since->getTimestamp() * 1000 + (int) $since->format('v'))]];

        foreach (['activity', 'hostname'] as $field) {
            if (! empty($conditions[$field])) {
                $match[$field] = $conditions[$field];
            }
        }
        if (isset($conditions['severity_max']) && $conditions['severity_max'] !== '') {
            $match['severity'] = ['$lte' => (int) $conditions['severity_max']];
        }
        if (! empty($conditions['device_id'])) {
            $match['device_id'] = (int) $conditions['device_id'];
        }
        if (! empty($conditions['q'])) {
            $match['message'] = new Regex(preg_quote((string) $conditions['q']), 'i');
        }

        if ($groupBy !== null) {
            $match[$groupBy] = ['$nin' => [null, '']];
        }

        $pipeline = [
            ['$match' => $match],
            ['$sort' => ['received_at' => -1, '_id' => -1]],
            ['$group' => [
                '_id' => $groupBy === null ? null : '$'.$groupBy,
                'total' => ['$sum' => 1],
                'last_id' => ['$first' => '$_id'],
            ]],
            ['$match' => ['total' => ['$gte' => $threshold]]],
            ['$sort' => ['total' => -1]],
            ['$limit' => 50],
        ];

        $rows = MongoLogEvent::raw(fn ($collection) => $collection->aggregate($pipeline));
        $groups = [];

        foreach ($rows as $row) {
            $groups[] = (object) [
                'gkey' => $row->_id,
                'total' => (int) $row->total,
                'last_id' => (string) $row->last_id,
            ];
        }

        return $groups;
    }

    public function networkActivityRows(DateTimeInterface $since): array
    {
        $activities = ['rdp_auth', 'rdp_connect', 'rdp_session', 'rdp_logon', 'rdp_failed', 'rdp_reconnect', 'rdp_disconnect', 'rdp_logoff', 'ssh_logon', 'ssh_failed', 'ssh_logoff', 'ssh_lockout', 'logon_failed', 'sudo_failed', 'su_failed', 'radius_reject', 'sip_auth_failed', 'logon_ok', 'logoff', 'net_in', 'net_out'];
        $rows = MongoLogEvent::raw(fn ($collection) => $collection->aggregate([
            ['$match' => [
                'received_at' => ['$gte' => new UTCDateTime($since->getTimestamp() * 1000 + (int) $since->format('v'))],
                'activity' => ['$in' => $activities],
            ]],
            ['$group' => [
                '_id' => [
                    'hostname' => '$hostname',
                    'peer_ip' => '$peer_ip',
                    'actor' => '$actor',
                    'activity' => '$activity',
                    'port' => '$port',
                ],
                'total' => ['$sum' => 1],
                'last_at' => ['$max' => '$received_at'],
            ]],
        ]));

        $result = [];
        foreach ($rows as $row) {
            // The group key arrives as `_id` or `id`, as an array or an object, depending on
            // how the driver hydrates raw results.
            $group = data_get($row, '_id') ?? data_get($row, 'id');
            $result[] = (object) [
                'hostname' => data_get($group, 'hostname'),
                'peer_ip' => data_get($group, 'peer_ip'),
                'actor' => data_get($group, 'actor'),
                'activity' => data_get($group, 'activity'),
                'port' => data_get($group, 'port'),
                'total' => (int) data_get($row, 'total'),
                'last_at' => data_get($row, 'last_at'),
            ];
        }

        return $result;
    }

    public function networkSummary(DateTimeInterface $since): array
    {
        $filter = ['received_at' => ['$gte' => new UTCDateTime($since->getTimestamp() * 1000 + (int) $since->format('v'))]];
        $activityFilter = $filter + ['activity' => ['$ne' => null]];
        $collection = MongoLogEvent::raw(fn ($collection) => $collection);

        return [
            'hosts' => count(array_filter($collection->distinct('hostname', $activityFilter), fn ($host) => $host !== null && $host !== '')),
            'total_events' => $collection->countDocuments($filter),
            'activity_events' => $collection->countDocuments($activityFilter),
        ];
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
