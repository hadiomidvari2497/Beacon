<?php

namespace App\Ingest\Parsers;

interface LogParser
{
    /**
     * Return null when the message is not one this parser understands.
     */
    public function parse(string $message, ?string $appName = null): ?ParsedLog;
}
