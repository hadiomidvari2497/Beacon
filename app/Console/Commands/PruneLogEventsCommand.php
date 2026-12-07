<?php

namespace App\Console\Commands;

use App\Ingest\Store\LogStore;
use Illuminate\Console\Command;

class PruneLogEventsCommand extends Command
{
    protected $signature = 'beacon:logs-prune {--days= : Keep this many days (default from config; 0 keeps everything)}';

    protected $description = 'Delete log events older than the retention period';

    public function handle(LogStore $store): int
    {
        $days = (int) ($this->option('days') ?? config('beacon.ingest.retention_days'));

        if ($days <= 0) {
            $this->info('Retention is disabled; nothing to prune.');

            return self::SUCCESS;
        }

        $deleted = $store->prune(now()->subDays($days));
        $this->info("Deleted {$deleted} log events older than {$days} days.");

        return self::SUCCESS;
    }
}
