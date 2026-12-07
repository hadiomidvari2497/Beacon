<?php

namespace App\Console\Commands;

use App\Ingest\Queue\IngestQueue;
use App\Ingest\SyslogProcessor;
use Illuminate\Console\Command;
use Throwable;

class SyslogProcessCommand extends Command
{
    protected $signature = 'beacon:syslog-process
        {--batch= : Messages per batch (default from config)}
        {--once : Process until the queue is empty, then exit}
        {--max-seconds=3600 : Exit after this many seconds so systemd restarts a fresh process (0 = never)}';

    protected $description = 'Parse queued syslog messages and store them as log events';

    private bool $stop = false;

    public function handle(IngestQueue $queue, SyslogProcessor $processor): int
    {
        $batch = max(1, (int) ($this->option('batch') ?: config('beacon.ingest.batch_size')));
        $once = (bool) $this->option('once');
        $maxSeconds = (int) $this->option('max-seconds');

        $this->installSignalHandlers();

        $recovered = $queue->recover();
        if ($recovered > 0) {
            $this->warn("Returned {$recovered} unacknowledged messages to the queue.");
        }

        $startedAt = time();
        $lastTick = 0;

        while (! $this->stop) {
            try {
                $processed = $processor->processBatch($batch);
            } catch (Throwable $e) {
                $this->error('Batch failed: '.$e->getMessage());
                report($e);

                if ($once) {
                    return self::FAILURE;
                }

                sleep(2);

                continue;
            }

            if ($once && $processed === 0) {
                break;
            }

            if ($processed === 0) {
                usleep(300_000);
            }

            $now = time();
            if ($now !== $lastTick) {
                $lastTick = $now;
                try {
                    $queue->heartbeat('worker');
                } catch (Throwable) {
                    // Redis hiccup; the next batch will surface it
                }
            }

            if ($maxSeconds > 0 && $now - $startedAt >= $maxSeconds) {
                break;
            }
        }

        return self::SUCCESS;
    }

    private function installSignalHandlers(): void
    {
        if (! function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $this->stop = true);
        pcntl_signal(SIGINT, fn () => $this->stop = true);
    }
}
