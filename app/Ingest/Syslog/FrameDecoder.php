<?php

namespace App\Ingest\Syslog;

/**
 * Splits a TCP syslog byte stream into messages. Supports octet-counting
 * (RFC 6587, "<len> <msg>") and newline-delimited framing, per message.
 */
final class FrameDecoder
{
    private string $buffer = '';

    public function __construct(private readonly int $maxFrameBytes = 65536) {}

    /**
     * @return list<string>
     */
    public function push(string $data): array
    {
        $this->buffer .= $data;
        $frames = [];

        while ($this->buffer !== '') {
            if (preg_match('/^(\d{1,6}) /', $this->buffer, $m) === 1) {
                $length = (int) $m[1];
                $header = strlen($m[0]);

                if ($length > 0 && $length <= $this->maxFrameBytes) {
                    if (strlen($this->buffer) < $header + $length) {
                        break;
                    }

                    $frames[] = substr($this->buffer, $header, $length);
                    $this->buffer = substr($this->buffer, $header + $length);

                    continue;
                }
            }

            $newline = strpos($this->buffer, "\n");

            if ($newline === false) {
                if (strlen($this->buffer) > $this->maxFrameBytes) {
                    $frames[] = substr($this->buffer, 0, $this->maxFrameBytes);
                    $this->buffer = '';
                }

                break;
            }

            $line = rtrim(substr($this->buffer, 0, $newline), "\r");
            $this->buffer = substr($this->buffer, $newline + 1);

            if ($line !== '') {
                $frames[] = $line;
            }
        }

        return $frames;
    }
}
