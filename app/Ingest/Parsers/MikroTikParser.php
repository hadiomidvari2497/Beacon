<?php

namespace App\Ingest\Parsers;

/**
 * MikroTik RouterOS remote-logging messages ("system,info,account user admin logged in from ...").
 */
final class MikroTikParser implements LogParser
{
    public function parse(string $message, ?string $appName = null): ?ParsedLog
    {
        if (preg_match('/login failure for user\s+(\S+)\s+from\s+([0-9a-f:.]+)\s+via\s+(\S+)/i', $message, $m) === 1) {
            return new ParsedLog('logon_failed', Support::text($m[1]), Support::ip($m[2]), $this->servicePort($m[3]));
        }

        if (preg_match('/user\s+(\S+)\s+logged in from\s+([0-9a-f:.]+)\s+via\s+(\S+)/i', $message, $m) === 1) {
            return new ParsedLog('logon_ok', Support::text($m[1]), Support::ip($m[2]), $this->servicePort($m[3]));
        }

        if (preg_match('/user\s+(\S+)\s+logged out from\s+([0-9a-f:.]+)\s+via\s+(\S+)/i', $message, $m) === 1) {
            return new ParsedLog('logoff', Support::text($m[1]), Support::ip($m[2]), $this->servicePort($m[3]));
        }

        // PPP / VPN accounts: "<user> logged in, 10.0.0.5" and "<user> logged out, ..."
        if (preg_match('/(?:^|\s)(\S+)\s+logged in,\s*([0-9a-f:.]+)/i', $message, $m) === 1 && str_contains($message, ',')) {
            return new ParsedLog('logon_ok', Support::text($m[1]), Support::ip($m[2]));
        }

        if (preg_match('/^(?:[a-z0-9-]+,)*[a-z0-9-]+\s+(\S+)\s+link\s+(up|down)\b/i', $message, $m) === 1
            || preg_match('/^(\S+)\s+link\s+(up|down)\b/i', $message, $m) === 1) {
            return new ParsedLog(strtolower($m[2]) === 'up' ? 'link_up' : 'link_down', Support::text($m[1]));
        }

        if (preg_match('/\b(?:added|changed|removed|moved)\s+by\s+(\S+)/i', $message, $m) === 1) {
            return new ParsedLog('config_change', Support::text($m[1]));
        }

        // Firewall "log" rule output, optionally with a user-chosen prefix.
        if (preg_match('/in:\S+.*?(?:proto\s+\S+(?:\s+\([^)]*\))?,\s*)([0-9a-f:.]+?)(?::(\d+))?->([0-9a-f:.]+?)(?::(\d+))?,/i', $message, $m) === 1) {
            $drop = preg_match('/drop|deny|block|reject/i', $message) === 1;

            $context = array_filter([
                'srcip' => Support::ip($m[1]),
                'srcport' => Support::port($m[2] ?? null),
                'dstip' => Support::ip($m[3]),
                'dstport' => Support::port($m[4] ?? null),
            ], fn ($value) => $value !== null);

            return new ParsedLog($drop ? 'fw_drop' : 'fw_log', null, Support::ip($m[1]), Support::port($m[4] ?? null), $context);
        }

        return null;
    }

    private function servicePort(string $via): ?int
    {
        return match (strtolower($via)) {
            'ssh' => 22,
            'telnet' => 23,
            'web' => 80,
            'web-ssl' => 443,
            'api' => 8728,
            'api-ssl' => 8729,
            'winbox' => 8291,
            'ftp' => 21,
            default => null,
        };
    }
}
