<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HealthController
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'service' => 'beacon-api',
            'version' => config('app.version', '0.1.0'),
        ]);
    }

    public function dependencies(): JsonResponse
    {
        $checks = [
            'mysql' => $this->checkMySql(),
            'mongodb' => $this->checkMongoDb(),
            'redis' => $this->checkRedis(),
        ];

        $healthy = ! in_array(false, $checks, true);

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'service' => 'beacon-api',
            'dependencies' => $checks,
        ], $healthy ? 200 : 503);
    }

    private function checkMySql(): bool
    {
        try {
            DB::select('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function checkMongoDb(): bool
    {
        try {
            DB::connection('mongodb')
                ->getMongoClient()
                ->selectDatabase(config('database.connections.mongodb.database'))
                ->command(['ping' => 1]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function checkRedis(): bool
    {
        try {
            return strtoupper((string) Redis::connection()->ping()) === 'PONG';
        } catch (Throwable) {
            return false;
        }
    }
}
