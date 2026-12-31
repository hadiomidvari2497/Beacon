<?php

namespace App\Ingest\Parsers;

/**
 * OpenSSH server messages on Linux (also covers Issabel/CentOS and Ubuntu hosts).
 */
final class SshdParser implements LogParser
{
    public function parse(string $message, ?string $appName = null): ?ParsedLog
    {
        if (preg_match('/Failed (?:password|publickey|keyboard-interactive\/pam) for (?:invalid user )?(\S+) from ([0-9a-f:.]+)(?: port (\d+))?/i', $message, $m) === 1) {
            return new ParsedLog('logon_failed', Support::text($m[1]), Support::ip($m[2]), 22, $this->client($m[3] ?? null));
        }

        if (preg_match('/Invalid user (\S*) from ([0-9a-f:.]+)(?: port (\d+))?/i', $message, $m) === 1) {
            return new ParsedLog('logon_failed', Support::text($m[1]), Support::ip($m[2]), 22, $this->client($m[3] ?? null));
        }

        if (preg_match('/pam_unix\(sshd:auth\): authentication failure;.*?rhost=([0-9a-f:.]+)(?:\s+user=(\S+))?/i', $message, $m) === 1) {
            return new ParsedLog('logon_failed', Support::text($m[2] ?? null), Support::ip($m[1]), 22);
        }

        if (preg_match('/Accepted (?:password|publickey|keyboard-interactive\/pam|gssapi\S*) for (\S+) from ([0-9a-f:.]+)(?: port (\d+))?/i', $message, $m) === 1) {
            return new ParsedLog('logon_ok', Support::text($m[1]), Support::ip($m[2]), 22, $this->client($m[3] ?? null));
        }

        return null;
    }

    /** @return array<string, int> */
    private function client(?string $port): array
    {
        $port = Support::port($port);

        return $port === null ? [] : ['srcport' => $port];
    }
}
