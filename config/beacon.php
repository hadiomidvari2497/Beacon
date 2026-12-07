<?php

return [
    'api_token_ttl_days' => (int) env('BEACON_API_TOKEN_TTL_DAYS', 30),

    'syslog' => [
        'host' => env('BEACON_SYSLOG_HOST', '0.0.0.0'),
        'udp_port' => (int) env('BEACON_SYSLOG_UDP_PORT', 514),
        'tcp_port' => (int) env('BEACON_SYSLOG_TCP_PORT', 514),
        'max_message_bytes' => (int) env('BEACON_SYSLOG_MAX_BYTES', 8192),
        // Zone used for BSD (RFC 3164) timestamps, which carry no zone of their own.
        'timezone' => env('BEACON_SYSLOG_TIMEZONE', 'UTC'),
    ],

    'ingest' => [
        'queue_key' => 'beacon:ingest:syslog',
        'processing_key' => 'beacon:ingest:syslog:processing',
        'stats_key' => 'beacon:ingest:stats',
        'heartbeat_prefix' => 'beacon:ingest:heartbeat:',
        'max_queue_length' => (int) env('BEACON_INGEST_MAX_QUEUE', 500000),
        'batch_size' => (int) env('BEACON_INGEST_BATCH', 500),
        // false: only devices registered with the sender's IP are stored.
        'accept_unknown_sources' => (bool) env('BEACON_INGEST_ACCEPT_UNKNOWN', false),
        'retention_days' => (int) env('BEACON_LOG_RETENTION_DAYS', 30),
    ],
];
