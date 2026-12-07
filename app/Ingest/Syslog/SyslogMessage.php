<?php

namespace App\Ingest\Syslog;

use DateTimeImmutable;

final readonly class SyslogMessage
{
    public function __construct(
        public ?int $facility,
        public ?int $severity,
        public ?DateTimeImmutable $occurredAt,
        public ?string $hostname,
        public ?string $appName,
        public string $message,
        public string $format,
    ) {}
}
