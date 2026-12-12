<?php

namespace App\Ingest\Parsers;

/**
 * Asterisk / Issabel: chan_sip and PJSIP registration problems and the security event log.
 */
final class AsteriskParser implements LogParser
{
    public function parse(string $message, ?string $appName = null): ?ParsedLog
    {
        if (str_contains($message, 'SecurityEvent=')) {
            return $this->securityEvent($message);
        }

        // chan_sip: Registration from '"1001" <sip:1001@10.0.0.1>' failed for '1.2.3.4:5060' - Wrong password
        if (preg_match("/Registration from '([^']*)' failed for '([^']+)'/i", $message, $m) === 1) {
            [$ip, $port] = $this->hostPort($m[2]);

            return new ParsedLog('sip_auth_failed', $this->extension($m[1]), $ip, $port);
        }

        // chan_sip: Registered SIP '1001' at 1.2.3.4:5060
        if (preg_match("/Registered SIP '([^']+)' at\s+([^\s]+)/i", $message, $m) === 1) {
            [$ip, $port] = $this->hostPort($m[2]);

            return new ParsedLog('sip_registered', Support::text($m[1]), $ip, $port);
        }

        // chan_sip: Peer '1001' is now Reachable / UNREACHABLE
        if (preg_match("/Peer '([^']+)' is now\s+(Reachable|UNREACHABLE|Lagged)/i", $message, $m) === 1) {
            return new ParsedLog(strtolower($m[2]) === 'unreachable' ? 'sip_unreachable' : 'sip_reachable', Support::text($m[1]));
        }

        // PJSIP: Contact 1001/sip:1001@1.2.3.4:5060 is now Reachable / Unreachable
        if (preg_match('/Contact\s+([^\/\s]+)\/sip:[^@\s]*@?([^\s;>]+)[^\n]*?\s+is now\s+(Reachable|Unreachable)/i', $message, $m) === 1) {
            [$ip, $port] = $this->hostPort($m[2]);

            return new ParsedLog(strtolower($m[3]) === 'reachable' ? 'sip_reachable' : 'sip_unreachable', Support::text($m[1]), $ip, $port);
        }

        return null;
    }

    private function securityEvent(string $message): ?ParsedLog
    {
        if (preg_match('/SecurityEvent="([^"]+)"/', $message, $e) !== 1) {
            return null;
        }

        $account = preg_match('/AccountID="([^"]*)"/', $message, $a) === 1 ? Support::text($a[1]) : null;
        $ip = null;
        $port = null;
        if (preg_match('/RemoteAddress="IPV[46]\/(?:UDP|TCP|TLS|WS|WSS)\/([^\/"]+)\/(\d+)"/', $message, $r) === 1) {
            $ip = Support::ip($r[1]);
            $port = Support::port($r[2]);
        }

        return match ($e[1]) {
            'InvalidAccountID', 'InvalidPassword', 'ChallengeResponseFailed', 'FailedACL', 'AuthMethodNotAllowed', 'InvalidTransport', 'ChallengeSent' => $e[1] === 'ChallengeSent'
                ? null
                : new ParsedLog('sip_auth_failed', $account, $ip, $port),
            'SuccessfulAuth' => new ParsedLog('sip_registered', $account, $ip, $port),
            default => null,
        };
    }

    private function extension(string $from): ?string
    {
        if (preg_match('/sip:([^@>;]+)@/i', $from, $m) === 1) {
            return Support::text($m[1]);
        }

        return preg_match('/"([^"]+)"/', $from, $m) === 1 ? Support::text($m[1]) : Support::text($from);
    }

    /**
     * @return array{0: ?string, 1: ?int}
     */
    private function hostPort(string $value): array
    {
        $value = trim($value, " \t'\"");
        if (preg_match('/^\[([0-9a-f:.]+)\](?::(\d+))?$/i', $value, $m) === 1) {
            return [Support::ip($m[1]), Support::port($m[2] ?? null)];
        }

        if (preg_match('/^([0-9.]+):(\d+)$/', $value, $m) === 1) {
            return [Support::ip($m[1]), Support::port($m[2])];
        }

        return [Support::ip($value), null];
    }
}
