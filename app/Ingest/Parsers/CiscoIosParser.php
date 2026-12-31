<?php

namespace App\Ingest\Parsers;

/**
 * Cisco IOS / IOS-XE messages of the form %FACILITY-SEVERITY-MNEMONIC: text.
 */
final class CiscoIosParser implements LogParser
{
    public function parse(string $message, ?string $appName = null): ?ParsedLog
    {
        if (preg_match('/%([A-Z0-9_]+)-(\d)-([A-Z0-9_]+):\s*(.*)$/s', $message, $m) !== 1) {
            return null;
        }

        [, $facility, , $mnemonic, $text] = $m;
        $code = $facility.'-'.$mnemonic;

        switch ($code) {
            case 'LINK-UPDOWN':
            case 'LINK-CHANGED':
            case 'LINEPROTO-UPDOWN':
                if (preg_match('/Interface\s+([^,\s]+).*?changed state to\s+(up|down|administratively down)/i', $text, $x) === 1) {
                    return new ParsedLog(strtolower($x[2]) === 'up' ? 'link_up' : 'link_down', Support::text($x[1]));
                }

                return null;

            case 'SEC_LOGIN-LOGIN_FAILED':
                return new ParsedLog(
                    'logon_failed',
                    $this->bracket($text, 'user'),
                    Support::ip($this->bracket($text, 'Source')),
                    Support::port($this->bracket($text, 'localport')),
                );

            case 'SEC_LOGIN-LOGIN_SUCCESS':
                return new ParsedLog(
                    'logon_ok',
                    $this->bracket($text, 'user'),
                    Support::ip($this->bracket($text, 'Source')),
                    Support::port($this->bracket($text, 'localport')),
                );

            case 'SYS-LOGOUT':
                if (preg_match('/User\s+(\S+)\s+has exited/i', $text, $x) === 1) {
                    preg_match('/\(([0-9a-f:.]+)\)/i', $text, $ip);

                    return new ParsedLog('logoff', Support::text($x[1]), Support::ip($ip[1] ?? null));
                }

                return null;

            case 'SYS-CONFIG_I':
                preg_match('/by\s+(\S+)(?:\s+on\s+\S+)?(?:\s+\(([0-9a-f:.]+)\))?/i', $text, $x);

                return new ParsedLog('config_change', Support::text($x[1] ?? null), Support::ip($x[2] ?? null));

            case 'SEC-IPACCESSLOGP':
            case 'SEC-IPACCESSLOGDP':
            case 'SEC-IPACCESSLOGRP':
                if (preg_match('/(denied|permitted)\s+(?:tcp|udp|icmp|\d+)\s+([0-9a-f:.]+)(?:\((\d+)\))?\s*->\s*([0-9a-f:.]+)(?:\((\d+)\))?/i', $text, $x) === 1) {
                    $context = array_filter([
                        'srcip' => Support::ip($x[2]),
                        'srcport' => Support::port($x[3] ?? null),
                        'dstip' => Support::ip($x[4]),
                        'dstport' => Support::port($x[5] ?? null),
                    ], fn ($value) => $value !== null);
                    $activity = strtolower($x[1]) === 'denied' ? 'acl_denied' : 'fw_log';

                    return new ParsedLog($activity, null, Support::ip($x[2]), Support::port($x[5] ?? null), $context);
                }

                return null;

            case 'DUAL-NBRCHANGE':
                if (preg_match('/Neighbor\s+([0-9a-f:.]+)/i', $text, $x) === 1) {
                    return new ParsedLog('neighbor_change', null, Support::ip($x[1]));
                }

                return null;

            case 'OSPF-ADJCHG':
                if (preg_match('/Nbr\s+([0-9a-f:.]+)/i', $text, $x) === 1) {
                    return new ParsedLog('neighbor_change', null, Support::ip($x[1]));
                }

                return null;

            case 'BGP-ADJCHANGE':
                if (preg_match('/neighbor\s+([0-9a-f:.]+)/i', $text, $x) === 1) {
                    return new ParsedLog('neighbor_change', null, Support::ip($x[1]));
                }

                return null;
        }

        return null;
    }

    private function bracket(string $text, string $key): ?string
    {
        return preg_match('/\['.preg_quote($key, '/').':\s*([^\]]*)\]/i', $text, $m) === 1
            ? Support::text($m[1])
            : null;
    }
}
