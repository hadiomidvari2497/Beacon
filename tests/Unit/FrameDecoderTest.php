<?php

namespace Tests\Unit;

use App\Ingest\Syslog\FrameDecoder;
use PHPUnit\Framework\TestCase;

class FrameDecoderTest extends TestCase
{
    public function test_it_splits_newline_delimited_messages_across_chunks(): void
    {
        $decoder = new FrameDecoder;

        $this->assertSame(['<13>one'], $decoder->push("<13>one\n<13>tw"));
        $this->assertSame(['<13>two', '<13>three'], $decoder->push("o\r\n<13>three\n"));
    }

    public function test_it_decodes_octet_counted_frames(): void
    {
        $decoder = new FrameDecoder;
        $first = '<13>Dec  7 10:00:00 host app: first';
        $second = "<13>Dec  7 10:00:00 host app: multi\nline";

        $stream = strlen($first).' '.$first.strlen($second).' '.$second;

        $this->assertSame([$first, $second], $decoder->push($stream));
    }

    public function test_it_waits_for_the_rest_of_a_split_octet_counted_frame(): void
    {
        $decoder = new FrameDecoder;
        $message = '<13>hello world';
        $stream = strlen($message).' '.$message;

        $this->assertSame([], $decoder->push(substr($stream, 0, 8)));
        $this->assertSame([$message], $decoder->push(substr($stream, 8)));
    }

    public function test_it_ignores_empty_lines_and_caps_runaway_input(): void
    {
        $decoder = new FrameDecoder(32);

        $this->assertSame(['<13>x'], $decoder->push("\n\n<13>x\n"));

        $frames = $decoder->push(str_repeat('a', 100));

        $this->assertCount(1, $frames);
        $this->assertSame(32, strlen($frames[0]));
    }
}
