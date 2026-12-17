<?php

namespace App\Ingest\Parsers;

/**
 * Structured meaning extracted from a log message.
 */
final readonly class ParsedLog
{
    /**
     * @param array<string, int|string> $context
     */
    public function __construct(
        public string $activity,
        public ?string $actor = null,
        public ?string $peerIp = null,
        public ?int $port = null,
        public array $context = [],
    ) {
    }
}
