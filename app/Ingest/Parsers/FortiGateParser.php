<?php

namespace App\Ingest\Parsers;

/**
 * Parses FortiGate native key=value Syslog messages (FortiOS 6 and 7).
 */
final class FortiGateParser implements LogParser
{
    private const TRAFFIC_FIELDS = [
        'srcip', 'dstip', 'srcport', 'dstport', 'proto', 'service', 'action',
        'policyid', 'policytype', 'srcintf', 'dstintf', 'sentbyte', 'rcvdbyte',
        'sentpkt', 'rcvdpkt', 'duration', 'sessionid', 'direction', 'app',
        'appcat', 'trandisp', 'transip', 'transport',
    ];

    public function parse(string $message, ?string $appName = null): ?ParsedLog
    {
        $fields = $this->fields($message);
        $type = strtolower($fields['type'] ?? '');

        if ($type === '') {
            return null;
        }

        $subtype = strtolower($fields['subtype'] ?? '');
        $action = strtolower($fields['action'] ?? '');
        $peerIp = $this->ip($fields['srcip'] ?? $fields['remip'] ?? $fields['src'] ?? null);
        $port = $this->port($fields['dstport'] ?? $fields['dport'] ?? null);
        $actor = $this->first($fields, ['user', 'unauthuser', 'xauthuser', 'vpnuser']);

        if ($type === 'traffic') {
            return new ParsedLog(
                in_array($action, ['deny', 'blocked', 'drop'], true) ? 'fw_drop' : 'fw_log',
                $actor,
                $peerIp,
                $port,
                $this->trafficContext($fields),
            );
        }

        if ($type === 'event' && in_array($subtype, ['system', 'user', 'admin'], true)) {
            $description = strtolower(implode(' ', [$fields['logdesc'] ?? '', $fields['msg'] ?? '', $message]));

            if (preg_match('/login failed|failed login|authentication failure/', $description) === 1) {
                return new ParsedLog('logon_failed', $actor, $peerIp);
            }

            if (preg_match('/login successful|logged in|admin login/', $description) === 1) {
                return new ParsedLog('logon_ok', $actor, $peerIp);
            }

            if (preg_match('/configuration|config changed|configured/', $description) === 1) {
                return new ParsedLog('config_change', $actor, $peerIp);
            }

            return null;
        }

        if ($type === 'vpn' || $subtype === 'vpn') {
            $description = strtolower(implode(' ', [$fields['logdesc'] ?? '', $action, $message]));
            $activity = preg_match('/down|disconnect|tunnel-down/', $description) === 1 ? 'vpn_down' : 'vpn_event';

            return new ParsedLog($activity, $actor, $peerIp, $port);
        }

        if ($type === 'utm' || in_array($subtype, ['ips', 'virus', 'webfilter', 'app-ctrl'], true)) {
            return new ParsedLog('security_alert', $actor, $peerIp, $port);
        }

        return null;
    }

    /**
     * Preserve common traffic fields in a typed, bounded structure; raw log text remains unchanged.
     *
     * @param array<string, string> $fields
     * @return array<string, int|string>
     */
    private function trafficContext(array $fields): array
    {
        $context = [];
        foreach (self::TRAFFIC_FIELDS as $key) {
            if (!isset($fields[$key]) || $fields[$key] === '') {
                continue;
            }

            $value = $fields[$key];
            if (in_array($key, ['srcip', 'dstip', 'transip'], true)) {
                if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
                    $context[$key] = $value;
                }
            } elseif (in_array($key, ['srcport', 'dstport', 'proto', 'policyid', 'sentbyte', 'rcvdbyte', 'sentpkt', 'rcvdpkt', 'duration', 'sessionid'], true)) {
                if (ctype_digit($value)) {
                    $context[$key] = (int) $value;
                }
            } else {
                $context[$key] = mb_substr($value, 0, 190);
            }
        }

        return $context;
    }

    /**
     * @return array<string, string>
     */
    private function fields(string $message): array
    {
        preg_match_all(
            '/([A-Za-z][A-Za-z0-9_]*)=("(?:\\\\.|[^"\\\\])*"|[^\s]+)/',
            $message,
            $matches,
            PREG_SET_ORDER,
        );

        $fields = [];
        foreach ($matches as $match) {
            $value = str_starts_with($match[2], '"')
                ? stripcslashes(substr($match[2], 1, -1))
                : $match[2];
            $fields[strtolower($match[1])] = $value;
        }

        return $fields;
    }

    private function first(array $fields, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($fields[$key]) && $fields[$key] !== '') {
                return mb_substr($fields[$key], 0, 190);
            }
        }

        return null;
    }

    private function ip(?string $value): ?string
    {
        return $value !== null && filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    private function port(?string $value): ?int
    {
        if ($value === null || ctype_digit($value) === false) {
            return null;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }
}
