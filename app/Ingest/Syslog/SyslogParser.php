<?php

namespace App\Ingest\Syslog;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Lenient syslog parser for RFC 5424 and the many flavours of RFC 3164
 * (including Cisco IOS "seq: *Mon dd hh:mm:ss.mmm:" and MikroTik output).
 * It never throws: unparseable input is returned as a raw message.
 */
final class SyslogParser
{
    private const MONTHS = [
        'Jan' => 1, 'Feb' => 2, 'Mar' => 3, 'Apr' => 4, 'May' => 5, 'Jun' => 6,
        'Jul' => 7, 'Aug' => 8, 'Sep' => 9, 'Oct' => 10, 'Nov' => 11, 'Dec' => 12,
    ];

    private const RFC5424 = '/^([1-9]\d{0,2}) (\S+) (\S+) (\S+) (\S+) (\S+) (-|(?:\[(?:[^\]\\\\]|\\\\.)*\])+)(?: (.*))?$/s';

    private const RFC3164_TIMESTAMP = '/^(?:\d+: )?[*.]?(?<mon>Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) +(?<day>\d{1,2}) (?:(?<year>\d{4}) )?(?<h>\d{2}):(?<mi>\d{2}):(?<s>\d{2})(?:\.(?<frac>\d{1,6}))?(?: (?<tz>UTC|GMT))?:? ?(?<rest>.*)$/s';

    private readonly DateTimeZone $utc;

    public function __construct(
        private readonly DateTimeZone $timezone = new DateTimeZone('UTC'),
        private readonly int $maxMessageBytes = 8192,
    ) {
        $this->utc = new DateTimeZone('UTC');
    }

    public function parse(string $raw, ?DateTimeImmutable $now = null): SyslogMessage
    {
        $now ??= new DateTimeImmutable('now', $this->utc);
        $text = $this->clean($raw);

        $facility = 1;
        $severity = 5;
        $body = $text;
        $hasPriority = false;

        if (preg_match('/^<(\d{1,3})>(.*)$/s', $text, $m) === 1 && (int) $m[1] <= 191) {
            $priority = (int) $m[1];
            $facility = intdiv($priority, 8);
            $severity = $priority % 8;
            $body = $m[2];
            $hasPriority = true;
        }

        if ($hasPriority && preg_match(self::RFC5424, $body, $p) === 1) {
            return $this->fromRfc5424($facility, $severity, $p);
        }

        if ($hasPriority) {
            return $this->fromRfc3164($facility, $severity, $body, $now);
        }

        return new SyslogMessage($facility, $severity, null, null, null, $this->truncate($body), 'raw');
    }

    /**
     * @param  array<int, string>  $p
     */
    private function fromRfc5424(int $facility, int $severity, array $p): SyslogMessage
    {
        $message = $p[8] ?? '';
        if (str_starts_with($message, "\xEF\xBB\xBF")) {
            $message = substr($message, 3);
        }

        return new SyslogMessage(
            $facility,
            $severity,
            $this->parseRfc3339($p[2]),
            $this->nilToNull($p[3]),
            $this->nilToNull($p[4]),
            $this->truncate($message),
            'rfc5424',
        );
    }

    private function fromRfc3164(int $facility, int $severity, string $body, DateTimeImmutable $now): SyslogMessage
    {
        $occurredAt = null;
        $hostname = null;
        $rest = $body;

        if (preg_match(self::RFC3164_TIMESTAMP, $body, $t) === 1) {
            $occurredAt = $this->buildBsdTimestamp($t, $now);
            $rest = $t['rest'];

            if (preg_match('/^([A-Za-z0-9][A-Za-z0-9._-]{0,254}) (.+)$/s', $rest, $h) === 1) {
                $hostname = $h[1];
                $rest = $h[2];
            }
        }

        $appName = null;
        if (preg_match('/^([A-Za-z0-9_.\/-]{1,48})(?:\[\d+\])?: ?(.*)$/s', $rest, $a) === 1) {
            $appName = $a[1];
            $rest = $a[2];
        }

        return new SyslogMessage($facility, $severity, $occurredAt, $hostname, $appName, $this->truncate($rest), 'rfc3164');
    }

    /**
     * @param  array<string, string>  $t
     */
    private function buildBsdTimestamp(array $t, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $zone = isset($t['tz']) && $t['tz'] !== '' ? $this->utc : $this->timezone;
        $month = self::MONTHS[$t['mon']];
        $day = (int) $t['day'];
        $explicitYear = ($t['year'] ?? '') !== '';
        $year = $explicitYear ? (int) $t['year'] : (int) $now->setTimezone($zone)->format('Y');

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        $fraction = str_pad($t['frac'] ?? '', 6, '0');
        $format = sprintf('%04d-%02d-%02d %s:%s:%s.%s', $year, $month, $day, $t['h'], $t['mi'], $t['s'], $fraction);

        try {
            $moment = new DateTimeImmutable($format, $zone);
        } catch (Throwable) {
            return null;
        }

        // BSD timestamps carry no year: a date far in the future means last year.
        if (! $explicitYear && $moment > $now->modify('+1 day')) {
            $moment = $moment->modify('-1 year');
        }

        return $moment->setTimezone($this->utc);
    }

    private function parseRfc3339(string $value): ?DateTimeImmutable
    {
        if ($value === '-' || preg_match('/^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(\.\d{1,6})?([Zz]|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return null;
        }

        try {
            return (new DateTimeImmutable($value))->setTimezone($this->utc);
        } catch (Throwable) {
            return null;
        }
    }

    private function nilToNull(string $value): ?string
    {
        return $value === '-' ? null : $value;
    }

    private function clean(string $raw): string
    {
        $text = rtrim(str_replace("\0", '', $raw), "\r\n");

        return mb_scrub($text, 'UTF-8');
    }

    private function truncate(string $message): string
    {
        return mb_strcut($message, 0, $this->maxMessageBytes, 'UTF-8');
    }
}
