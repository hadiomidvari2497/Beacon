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
        'appcat', 'trandisp', 'transip', 'transport', 'url', 'hostname',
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
        $peerIp = $this->ip($fields['srcip'] ?? $fields['remip'] ?? $fields['src'] ?? null) ?? $this->adminAddress($fields);
        $port = $this->port($fields['dstport'] ?? $fields['dport'] ?? null) ?? $this->adminPort($fields);
        $actor = $this->first($fields, ['user', 'unauthuser', 'xauthuser', 'vpnuser']);

        if ($type === 'traffic') {
            $blocked = in_array($action, ['deny', 'blocked', 'drop', 'dropped'], true)
                || strtolower($fields['utmaction'] ?? '') === 'block';

            return new ParsedLog($blocked ? 'fw_drop' : 'fw_log', $actor, $peerIp, $port, $this->trafficContext($fields));
        }

        if ($type === 'event' && in_array($subtype, ['system', 'user', 'admin'], true)) {
            $description = strtolower(implode(' ', [$fields['logdesc'] ?? '', $fields['msg'] ?? '', $message]));

            if ($this->failedLogin($fields, $description)) {
                return new ParsedLog('logon_failed', $actor, $peerIp);
            }

            if (preg_match('/logout|logged out|log out/', $description) === 1) {
                return new ParsedLog('logoff', $actor, $peerIp);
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

            if ($this->failedLogin($fields, $description)) {
                return new ParsedLog('logon_failed', $actor, $peerIp, $port);
            }

            $activity = preg_match('/down|disconnect|tunnel-down/', $description) === 1 ? 'vpn_down' : 'vpn_event';

            return new ParsedLog($activity, $actor, $peerIp, $port);
        }

        if ($type === 'utm' || in_array($subtype, ['ips', 'virus', 'webfilter', 'app-ctrl'], true)) {
            $allowedWeb = $subtype === 'webfilter' && ! in_array($action, ['blocked', 'deny', 'block'], true);

            return new ParsedLog($allowedWeb ? 'web_access' : 'security_alert', $actor, $peerIp, $port, $this->trafficContext($fields));
        }

        return null;
    }

    /**
     * Preserve common traffic fields in a typed, bounded structure; raw log text remains unchanged.
     *
     * @param  array<string, string>  $fields
     * @return array<string, int|string>
     */
    private function trafficContext(array $fields): array
    {
        $context = [];
        foreach (self::TRAFFIC_FIELDS as $key) {
            if (! isset($fields[$key]) || $fields[$key] === '') {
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
     * @param  array<string, string>  $fields
     */
    private function failedLogin(array $fields, string $description): bool
    {
        if (preg_match('/login fail|ssl-login-fail|failed login|authentication fail|auth fail|invalid user/', $description) === 1) {
            return true;
        }

        return in_array(strtolower($fields['status'] ?? ''), ['failed', 'fail', 'failure'], true)
            && in_array(strtolower($fields['action'] ?? ''), ['login', 'auth', 'authentication'], true);
    }

    /**
     * The management service an admin used, from ui="ssh(ip)", "https(ip)" or "telnet(ip)".
     *
     * @param  array<string, string>  $fields
     */
    private function adminPort(array $fields): ?int
    {
        if (preg_match('/^(https|http|ssh|telnet)\b/i', $fields['ui'] ?? '', $match) !== 1) {
            return null;
        }

        return ['https' => 443, 'http' => 80, 'ssh' => 22, 'telnet' => 23][strtolower($match[1])];
    }

    /**
     * Admin events may contain the client address only in ui="https(ip)" or msg.
     *
     * @param  array<string, string>  $fields
     */
    private function adminAddress(array $fields): ?string
    {
        foreach ([$fields['ui'] ?? '', $fields['msg'] ?? ''] as $text) {
            if (preg_match('/\\b[a-z]+\\(([0-9a-f:.]+?)(?::\\d+)?\\)/i', $text, $match) === 1) {
                $address = $this->ip($match[1]);
                if ($address !== null) {
                    return $address;
                }
            }
        }

        return null;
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
