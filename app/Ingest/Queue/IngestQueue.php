<?php

namespace App\Ingest\Queue;

/**
 * Buffer between the receiver and the processor, plus shared ingest counters.
 * Claimed items stay in a "processing" area until acknowledge() so a crash
 * or database failure never loses them (recover() puts them back).
 */
interface IngestQueue
{
    /**
     * @param  list<array<string, mixed>>  $items
     */
    public function push(array $items): void;

    public function length(): int;

    /**
     * @return list<array<string, mixed>>
     */
    public function claim(int $max): array;

    public function acknowledge(): void;

    /**
     * Return unacknowledged claims to the queue; returns how many.
     */
    public function recover(): int;

    public function incrementStat(string $name, int $by = 1): void;

    /**
     * @return array<string, int>
     */
    public function stats(): array;

    public function heartbeat(string $component): void;

    public function lastHeartbeat(string $component): ?int;
}
