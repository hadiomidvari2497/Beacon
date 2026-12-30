<?php

namespace App\Providers;

use App\Ingest\DeviceResolver;
use App\Ingest\Queue\IngestQueue;
use App\Ingest\Queue\RedisIngestQueue;
use App\Ingest\Store\DatabaseLogStore;
use App\Ingest\Store\LogStore;
use App\Ingest\Store\MongoLogStore;
use App\Ingest\Syslog\SyslogParser;
use App\Ingest\SyslogProcessor;
use DateTimeZone;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(IngestQueue::class, fn ($app) => new RedisIngestQueue(
            $app->make(RedisFactory::class),
            config('beacon.ingest.queue_key'),
            config('beacon.ingest.processing_key'),
            config('beacon.ingest.stats_key'),
            config('beacon.ingest.heartbeat_prefix'),
        ));

        $this->app->singleton(LogStore::class, fn ($app) => $app->environment('testing')
            ? new DatabaseLogStore()
            : new MongoLogStore());

        $this->app->singleton(SyslogParser::class, fn () => new SyslogParser(
            new DateTimeZone((string) config('beacon.syslog.timezone')),
            (int) config('beacon.syslog.max_message_bytes'),
        ));

        $this->app->singleton(DeviceResolver::class);

        $this->app->singleton(SyslogProcessor::class, fn ($app) => new SyslogProcessor(
            $app->make(IngestQueue::class),
            $app->make(SyslogParser::class),
            $app->make(LogStore::class),
            $app->make(DeviceResolver::class),
            (bool) config('beacon.ingest.accept_unknown_sources'),
        ));
    }

    public function boot(): void
    {
        //
    }
}
