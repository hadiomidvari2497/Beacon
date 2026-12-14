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

    'enrollment' => [
        // Agents may register themselves; they stay pending until approved in the panel.
        'enabled' => (bool) env('BEACON_AGENT_ENROLLMENT', true),
        'max_pending' => (int) env('BEACON_AGENT_MAX_PENDING', 50),
    ],

    'agent' => [
        // Used by the "install over SSH" button when this server's HTTPS certificate is self-signed.
        // tls_pin: SHA-256 fingerprint of the certificate; the installer checks it and agents trust it.
        'tls_pin' => env('BEACON_AGENT_TLS_PIN'),
        // true: skip certificate checks when the remote host downloads the agent (less safe than a pin).
        'insecure_download' => (bool) env('BEACON_AGENT_INSECURE_DOWNLOAD', false),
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
