<?php

namespace Tests\Unit;

use App\Ingest\Syslog\SyslogParser;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

class SyslogParserTest extends TestCase
{
    private function parser(string $timezone = 'UTC'): SyslogParser
    {
        return new SyslogParser(new DateTimeZone($timezone));
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC'));
    }

    public function test_it_parses_rfc5424_with_structured_data(): void
    {
        $raw = '<165>1 2026-12-07T10:15:30.123Z fw-01 nginx 4321 ID47 [exampleSDID@32473 iut="3" eventSource="App \\] x"] Request failed';

        $message = $this->parser()->parse($raw, $this->now());

        $this->assertSame('rfc5424', $message->format);
        $this->assertSame(20, $message->facility);
        $this->assertSame(5, $message->severity);
        $this->assertSame('fw-01', $message->hostname);
        $this->assertSame('nginx', $message->appName);
        $this->assertSame('Request failed', $message->message);
        $this->assertSame('2026-12-07 10:15:30.123000', $message->occurredAt?->format('Y-m-d H:i:s.u'));
    }

    public function test_it_parses_rfc5424_nil_values_and_converts_offsets_to_utc(): void
    {
        $message = $this->parser()->parse('<14>1 2026-12-07T13:45:00+03:30 - - - - - hello', $this->now());

        $this->assertNull($message->hostname);
        $this->assertNull($message->appName);
        $this->assertSame('hello', $message->message);
        $this->assertSame('2026-12-07 10:15:00', $message->occurredAt?->format('Y-m-d H:i:s'));
    }

    public function test_it_parses_traditional_linux_syslog(): void
    {
        $message = $this->parser()->parse('<38>Dec  7 10:00:01 web-01 sshd[812]: Failed password for root from 10.0.0.9', $this->now());

        $this->assertSame('rfc3164', $message->format);
        $this->assertSame(4, $message->facility);
        $this->assertSame(6, $message->severity);
        $this->assertSame('web-01', $message->hostname);
        $this->assertSame('sshd', $message->appName);
        $this->assertSame('Failed password for root from 10.0.0.9', $message->message);
        $this->assertSame('2026-12-07 10:00:01', $message->occurredAt?->format('Y-m-d H:i:s'));
    }

    public function test_it_parses_cisco_ios_with_sequence_number_and_milliseconds(): void
    {
        $raw = '<189>124: *Dec  7 10:00:00.123: %LINK-3-UPDOWN: Interface GigabitEthernet0/1, changed state to down';

        $message = $this->parser()->parse($raw, $this->now());

        $this->assertSame(23, $message->facility);
        $this->assertSame(5, $message->severity);
        $this->assertNull($message->hostname);
        $this->assertNull($message->appName);
        $this->assertSame('%LINK-3-UPDOWN: Interface GigabitEthernet0/1, changed state to down', $message->message);
        $this->assertSame('2026-12-07 10:00:00.123000', $message->occurredAt?->format('Y-m-d H:i:s.u'));
    }

    public function test_it_parses_cisco_ios_with_year_and_timezone_markers(): void
    {
        $raw = '<189>7: Dec  7 2026 10:00:00.5 UTC: %SYS-5-CONFIG_I: Configured from console by admin';

        $message = $this->parser('Asia/Tehran')->parse($raw, $this->now());

        $this->assertSame('%SYS-5-CONFIG_I: Configured from console by admin', $message->message);
        $this->assertSame('2026-12-07 10:00:00.500000', $message->occurredAt?->format('Y-m-d H:i:s.u'));
    }

    public function test_it_parses_mikrotik_topics_as_message_not_hostname(): void
    {
        $message = $this->parser()->parse('<30>Dec  7 10:00:00 MikroTik system,info,account user admin logged in from 10.0.0.2 via winbox', $this->now());

        $this->assertSame('MikroTik', $message->hostname);
        $this->assertNull($message->appName);
        $this->assertSame('system,info,account user admin logged in from 10.0.0.2 via winbox', $message->message);

        $withoutHost = $this->parser()->parse('<30>Dec  7 10:00:00 system,info,account user admin logged out', $this->now());

        $this->assertNull($withoutHost->hostname);
        $this->assertSame('system,info,account user admin logged out', $withoutHost->message);
    }

    public function test_bsd_timestamps_use_the_configured_timezone(): void
    {
        $message = $this->parser('Asia/Tehran')->parse('<13>Dec  7 13:30:00 host app: hi', $this->now());

        $this->assertSame('2026-12-07 10:00:00', $message->occurredAt?->format('Y-m-d H:i:s'));
    }

    public function test_bsd_timestamp_far_in_the_future_belongs_to_the_previous_year(): void
    {
        $now = new DateTimeImmutable('2026-01-02 00:00:00', new DateTimeZone('UTC'));

        $message = $this->parser()->parse('<13>Dec 31 23:59:59 host app: late arrival', $now);

        $this->assertSame('2025-12-31 23:59:59', $message->occurredAt?->format('Y-m-d H:i:s'));
    }

    public function test_message_without_priority_gets_rfc3164_defaults(): void
    {
        $message = $this->parser()->parse("plain text without priority\n", $this->now());

        $this->assertSame('raw', $message->format);
        $this->assertSame(1, $message->facility);
        $this->assertSame(5, $message->severity);
        $this->assertSame('plain text without priority', $message->message);
        $this->assertNull($message->occurredAt);
    }

    public function test_invalid_dates_and_priorities_do_not_break_parsing(): void
    {
        $badDate = $this->parser()->parse('<13>Feb 30 10:00:00 host app: odd', $this->now());
        $this->assertNull($badDate->occurredAt);

        $badPriority = $this->parser()->parse('<999>Dec  7 10:00:00 host app: odd', $this->now());
        $this->assertSame('raw', $badPriority->format);
    }

    public function test_it_scrubs_invalid_utf8_and_truncates_long_messages(): void
    {
        $parser = new SyslogParser(new DateTimeZone('UTC'), 16);

        $message = $parser->parse("<13>Dec  7 10:00:00 host app: bad\xFF\xFEbytes and a very long tail that must be cut", $this->now());

        $this->assertTrue(mb_check_encoding($message->message, 'UTF-8'));
        $this->assertTrue(strlen($message->message) <= 16);
    }

    public function test_it_handles_priority_only_and_empty_input(): void
    {
        $this->assertSame('', $this->parser()->parse('<13>', $this->now())->message);
        $this->assertSame('', $this->parser()->parse('', $this->now())->message);
    }
}
