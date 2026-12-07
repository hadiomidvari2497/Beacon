<?php

namespace App\Http\Controllers\Api;

use App\Ingest\Queue\IngestQueue;
use Illuminate\Http\JsonResponse;
use Throwable;

class IngestStatusController
{
    private const ALIVE_SECONDS = 15;

    public function __invoke(IngestQueue $queue): JsonResponse
    {
        try {
            return response()->json([
                'receiver' => $this->component($queue, 'receiver'),
                'worker' => $this->component($queue, 'worker'),
                'queue_length' => $queue->length(),
                'counters' => $queue->stats(),
            ]);
        } catch (Throwable) {
            return response()->json(['message' => 'Ingest queue is unavailable.'], 503);
        }
    }

    /**
     * @return array{alive: bool, last_seen_at: string|null}
     */
    private function component(IngestQueue $queue, string $name): array
    {
        $seen = $queue->lastHeartbeat($name);

        return [
            'alive' => $seen !== null && time() - $seen <= self::ALIVE_SECONDS,
            'last_seen_at' => $seen === null ? null : gmdate('Y-m-d\TH:i:s\Z', $seen),
        ];
    }
}
