<?php

namespace App\Ingest\Store;

use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;

interface LogStore
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function insert(array $rows): void;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function search(array $filters, int $perPage): CursorPaginator;

    public function find(string $id): ?object;

    /**
     * @param  array<string, mixed>  $conditions
     * @return list<object{gkey: mixed, total: int, last_id: string|int}>
     */
    public function thresholdGroups(array $conditions, DateTimeInterface $since, ?string $groupBy, int $threshold): array;

    /** @return list<object> */
    public function networkActivityRows(DateTimeInterface $since): array;

    /** @return array{hosts: int, total_events: int, activity_events: int} */
    public function networkSummary(DateTimeInterface $since): array;

    public function prune(DateTimeInterface $before, int $chunkSize = 10000): int;
}
