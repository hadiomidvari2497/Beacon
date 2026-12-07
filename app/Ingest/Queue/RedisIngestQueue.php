<?php

namespace App\Ingest\Queue;

use Illuminate\Contracts\Redis\Factory;

final class RedisIngestQueue implements IngestQueue
{
    private const CLAIM_SCRIPT = <<<'LUA'
local items = {}
for i = 1, tonumber(ARGV[1]) do
    local value = redis.call('LMOVE', KEYS[1], KEYS[2], 'RIGHT', 'LEFT')
    if not value then break end
    items[#items + 1] = value
end
return items
LUA;

    private const RECOVER_SCRIPT = <<<'LUA'
local moved = 0
while true do
    local value = redis.call('LMOVE', KEYS[2], KEYS[1], 'RIGHT', 'RIGHT')
    if not value then break end
    moved = moved + 1
end
return moved
LUA;

    public function __construct(
        private readonly Factory $redis,
        private readonly string $queueKey,
        private readonly string $processingKey,
        private readonly string $statsKey,
        private readonly string $heartbeatPrefix,
    ) {}

    public function push(array $items): void
    {
        if ($items === []) {
            return;
        }

        $payloads = array_map(
            static fn (array $item): string => json_encode(
                $item,
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ),
            $items,
        );

        $this->redis->connection()->lpush($this->queueKey, ...$payloads);
    }

    public function length(): int
    {
        return (int) $this->redis->connection()->llen($this->queueKey);
    }

    public function claim(int $max): array
    {
        $values = $this->redis->connection()->eval(
            self::CLAIM_SCRIPT,
            2,
            $this->queueKey,
            $this->processingKey,
            $max,
        );

        $items = [];
        foreach ((array) $values as $value) {
            $decoded = json_decode((string) $value, true);
            if (is_array($decoded)) {
                $items[] = $decoded;
            }
        }

        return $items;
    }

    public function acknowledge(): void
    {
        $this->redis->connection()->del($this->processingKey);
    }

    public function recover(): int
    {
        return (int) $this->redis->connection()->eval(
            self::RECOVER_SCRIPT,
            2,
            $this->queueKey,
            $this->processingKey,
        );
    }

    public function incrementStat(string $name, int $by = 1): void
    {
        $this->redis->connection()->hincrby($this->statsKey, $name, $by);
    }

    public function stats(): array
    {
        $values = $this->redis->connection()->hgetall($this->statsKey);

        return array_map('intval', is_array($values) ? $values : []);
    }

    public function heartbeat(string $component): void
    {
        $this->redis->connection()->setex($this->heartbeatPrefix.$component, 60, (string) time());
    }

    public function lastHeartbeat(string $component): ?int
    {
        $value = $this->redis->connection()->get($this->heartbeatPrefix.$component);

        return $value === null || $value === false ? null : (int) $value;
    }
}
