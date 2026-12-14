<?php

namespace App\Ingest\Parsers;

/**
 * Runs the vendor parsers in order; the first one that understands the message wins.
 */
final class LogEnricher
{
    /**
     * @param  list<LogParser>  $parsers
     */
    public function __construct(private readonly array $parsers) {}

    public static function default(): self
    {
        return new self([
            new CiscoIosParser,
            new MikroTikParser,
            new FortiGateParser,
            new AsteriskParser,
            new FreeRadiusParser,
            new SshdParser,
        ]);
    }

    public function enrich(string $message, ?string $appName = null): ?ParsedLog
    {
        foreach ($this->parsers as $parser) {
            $parsed = $parser->parse($message, $appName);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return null;
    }
}
