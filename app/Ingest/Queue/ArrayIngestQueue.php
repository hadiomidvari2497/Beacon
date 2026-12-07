<?php

namespace App\Ingest\Queue;

/**
 * In-memory queue with the same semantics as RedisIngestQueue, for tests.
 */
final class ArrayIngestQueue implements IngestQueue
{
    /** @var list<array<string, mixed>> */
    private array $queue = [];

    /** @var list<array<string, mixed>> */
    private array $processing = [];

    /** @var array<string, int> */
    private array $stats = [];

    /** @var array<string, int> */
    private array $heartbeats = [];

    public function push(array $items): void
    {
        foreach ($items as $item) {
            $this->queue[] = $item;
        }
    }

    public function length(): int
    {
        return count($this->queue);
    }

    public function claim(int $max): array
    {
        $claimed = array_splice($this->queue, 0, $max);
        array_push($this->processing, ...$claimed);

        return $claimed;
    }

    public function acknowledge(): void
    {
        $this->processing = [];
    }

    public function recover(): int
    {
        $count = count($this->processing);
        $this->queue = [...$this->processing, ...$this->queue];
        $this->processing = [];

        return $count;
    }

    public function incrementStat(string $name, int $by = 1): void
    {
        $this->stats[$name] = ($this->stats[$name] ?? 0) + $by;
    }

    public function stats(): array
    {
        return $this->stats;
    }

    public function heartbeat(string $component): void
    {
        $this->heartbeats[$component] = time();
    }

    public function lastHeartbeat(string $component): ?int
    {
        return $this->heartbeats[$component] ?? null;
    }
}
