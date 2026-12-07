<?php

namespace App\Console\Commands;

use App\Ingest\Queue\IngestQueue;
use App\Ingest\Syslog\FrameDecoder;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Throwable;

class SyslogReceiveCommand extends Command
{
    protected $signature = 'beacon:syslog-receive
        {--host= : Address to listen on (default from config)}
        {--udp-port= : UDP port, 0 disables UDP}
        {--tcp-port= : TCP port, 0 disables TCP}';

    protected $description = 'Receive syslog over UDP/TCP and push raw messages to the ingest queue';

    private const MAX_TCP_CLIENTS = 256;

    private const TCP_IDLE_SECONDS = 300;

    private bool $stop = false;

    /** @var array<string, int> */
    private array $pendingStats = [];

    public function handle(IngestQueue $queue): int
    {
        $host = (string) ($this->option('host') ?: config('beacon.syslog.host'));
        $udpPort = (int) ($this->option('udp-port') ?? config('beacon.syslog.udp_port'));
        $tcpPort = (int) ($this->option('tcp-port') ?? config('beacon.syslog.tcp_port'));
        $maxBytes = (int) config('beacon.syslog.max_message_bytes');
        $maxQueue = (int) config('beacon.ingest.max_queue_length');

        $udp = null;
        $tcp = null;

        if ($udpPort > 0) {
            $udp = @stream_socket_server("udp://{$host}:{$udpPort}", $errno, $error, STREAM_SERVER_BIND);
            if ($udp === false) {
                $this->error("Cannot bind UDP {$host}:{$udpPort}: {$error}");

                return self::FAILURE;
            }
            stream_set_blocking($udp, false);
        }

        if ($tcpPort > 0) {
            $tcp = @stream_socket_server("tcp://{$host}:{$tcpPort}", $errno, $error);
            if ($tcp === false) {
                $this->error("Cannot bind TCP {$host}:{$tcpPort}: {$error}");

                return self::FAILURE;
            }
            stream_set_blocking($tcp, false);
        }

        if ($udp === null && $tcp === null) {
            $this->error('Both UDP and TCP are disabled; nothing to listen on.');

            return self::FAILURE;
        }

        $this->installSignalHandlers();
        $this->info(sprintf('Syslog receiver listening on %s (udp=%s, tcp=%s)', $host, $udpPort ?: 'off', $tcpPort ?: 'off'));

        /** @var array<int, array{stream: resource, ip: string, decoder: FrameDecoder, last: int}> $clients */
        $clients = [];
        $utc = new DateTimeZone('UTC');
        $queueLength = 0;
        $lastTick = 0;
        $lastReport = time();
        $reported = ['udp' => 0, 'tcp' => 0, 'dropped' => 0];

        while (! $this->stop) {
            $read = [];
            if ($udp !== null) {
                $read[] = $udp;
            }
            if ($tcp !== null) {
                $read[] = $tcp;
            }
            foreach ($clients as $client) {
                $read[] = $client['stream'];
            }

            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 1);

            $batch = [];

            if ($ready !== false && $ready > 0) {
                foreach ($read as $stream) {
                    if ($stream === $udp) {
                        for ($i = 0; $i < 500; $i++) {
                            $data = @stream_socket_recvfrom($udp, 65535, 0, $peer);
                            if ($data === false || $data === '') {
                                break;
                            }
                            $batch[] = $this->item($this->peerIp((string) $peer), 'udp', $data, $maxBytes, $utc);
                        }

                        continue;
                    }

                    if ($stream === $tcp) {
                        $connection = @stream_socket_accept($tcp, 0, $peer);
                        if ($connection === false) {
                            continue;
                        }
                        if (count($clients) >= self::MAX_TCP_CLIENTS) {
                            fclose($connection);
                            $this->pendingStats['tcp_rejected'] = ($this->pendingStats['tcp_rejected'] ?? 0) + 1;

                            continue;
                        }
                        stream_set_blocking($connection, false);
                        $clients[(int) $connection] = [
                            'stream' => $connection,
                            'ip' => $this->peerIp((string) $peer),
                            'decoder' => new FrameDecoder($maxBytes * 2),
                            'last' => time(),
                        ];

                        continue;
                    }

                    $id = (int) $stream;
                    if (! isset($clients[$id])) {
                        continue;
                    }

                    $data = fread($stream, 65535);
                    if ($data === false || ($data === '' && feof($stream))) {
                        fclose($stream);
                        unset($clients[$id]);

                        continue;
                    }

                    $clients[$id]['last'] = time();
                    foreach ($clients[$id]['decoder']->push($data) as $frame) {
                        $batch[] = $this->item($clients[$id]['ip'], 'tcp', $frame, $maxBytes, $utc);
                    }
                }
            }

            if ($batch !== []) {
                $this->enqueue($queue, $batch, $queueLength, $maxQueue);
            }

            $now = time();
            if ($now !== $lastTick) {
                $lastTick = $now;

                foreach ($clients as $id => $client) {
                    if ($now - $client['last'] > self::TCP_IDLE_SECONDS) {
                        fclose($client['stream']);
                        unset($clients[$id]);
                    }
                }

                try {
                    $this->flushStats($queue);
                    $queue->heartbeat('receiver');
                    $queueLength = $queue->length();
                } catch (Throwable $e) {
                    $this->warn('Redis unavailable: '.$e->getMessage());
                }
            }

            if ($now - $lastReport >= 60) {
                $lastReport = $now;
                $this->line(sprintf('queue=%d tcp_clients=%d', $queueLength, count($clients)));
            }
        }

        foreach ($clients as $client) {
            fclose($client['stream']);
        }
        try {
            $this->flushStats($queue);
        } catch (Throwable) {
            // shutting down; counters are best effort
        }
        $this->info('Syslog receiver stopped.');

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string, mixed>>  $batch
     */
    private function enqueue(IngestQueue $queue, array $batch, int &$queueLength, int $maxQueue): void
    {
        $count = count($batch);
        $protocol = $batch[0]['protocol'];

        if ($maxQueue > 0 && $queueLength >= $maxQueue) {
            $this->pendingStats['dropped_backpressure'] = ($this->pendingStats['dropped_backpressure'] ?? 0) + $count;

            return;
        }

        try {
            $queue->push($batch);
            $queueLength += $count;
            foreach ($batch as $item) {
                $key = 'received_'.$item['protocol'];
                $this->pendingStats[$key] = ($this->pendingStats[$key] ?? 0) + 1;
            }
        } catch (Throwable $e) {
            $this->pendingStats['dropped_queue_error'] = ($this->pendingStats['dropped_queue_error'] ?? 0) + $count;
            $this->warn("Could not enqueue {$count} {$protocol} messages: ".$e->getMessage());
        }
    }

    private function flushStats(IngestQueue $queue): void
    {
        foreach ($this->pendingStats as $name => $value) {
            $queue->incrementStat($name, $value);
        }
        $this->pendingStats = [];
    }

    /**
     * @return array{ip: string, protocol: string, received_at: string, raw: string}
     */
    private function item(string $ip, string $protocol, string $data, int $maxBytes, DateTimeZone $utc): array
    {
        return [
            'ip' => $ip,
            'protocol' => $protocol,
            'received_at' => (new DateTimeImmutable('now', $utc))->format('Y-m-d H:i:s.u'),
            'raw' => mb_scrub(substr($data, 0, $maxBytes + 512), 'UTF-8'),
        ];
    }

    private function peerIp(string $peer): string
    {
        $position = strrpos($peer, ':');
        $ip = $position === false ? $peer : substr($peer, 0, $position);

        return trim($ip, '[]');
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
