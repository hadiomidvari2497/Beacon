<?php

namespace App\\Ingest\\Store;

use DateTimeInterface;
use Illuminate\\Contracts\\Pagination\\CursorPaginator;

/**
 * Storage for normalized log events. MySQL is the interim implementation;
 * a dedicated engine can replace it after the storage benchmark.
 */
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

    public function prune(DateTimeInterface $before, int $chunkSize = 10000): int;
}
