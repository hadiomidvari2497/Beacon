<?php

namespace App\Ingest\Syslog;

/**
 * Extracts useful, vendor-neutral activity fields from common RouterOS and
 * FortiOS message bodies. The original syslog message is always retained.
 */
final class SyslogActivityNormalizer
{
    /**
     * @return array{activity: ?string, peer_ip: ?string, port: ?int, actor: ?string}
     */
    public function normalize(string $message): array
    {
        $result = ['activity' => null, 'peer_ip' => null, 'port' => null, 'actor' => null];

        if ($message === '') {
            return $result;
        }

        // FortiOS native key=value logs (quoted values may contain spaces).
        $fields = $this->keyValueFields($message);
        if (isset($fields['type'])) {
            return $this->fortiGate($message, $fields, $result);
        }

        return $this->mikroTik($message, $result);
    }

    /**
     * @return array<string, string>
     */
    private function keyValueFields(string $message): array
    {
        preg_match_all('/([A-Za-z][A-Za-z0-9_]*)=("((?:\\\\.|[^"\\\\])*)"|([^\\s]+))/', $message, $matches, PREG_SET_ORDER);

        $fields = [];
        foreach ($matches as $match) {
            $value = $match[3] !== '' || str_starts_with($match[2], '"') ? stripcslashes($match[3]) : $match[4];
            $fields[strtolower($match[1])] = $value;
        }

        return $fields;
    }

    /**
     * @param array<string, string>                                                  $fields
     * @param array{activity: ?string, peer_ip: ?string, port: ?int, actor: ?string} $result
     * @return array{activity: ?string, peer_ip: ?string, port: ?int, actor: ?string}
     */
    private function fortiGate(string $message, array $fields, array $result): array
    {
        $type = strtolower($fields['type'] ?? '');
        $subtype = strtolower($fields['subtype'] ?? '');
        $action = strtolower($fields['action'] ?? '');
        $result['peer_ip'] = $this->ip($fields['srcip'] ?? $fields['remip'] ?? $fields['src'] ?? null);
        $result['port'] = $this->port($fields['dstport'] ?? $fields['dport'] ?? null);
        $result['actor'] = $this->first($fields, ['user', 'unauthuser', 'xauthuser', 'vpnuser']);

        if ($type === 'traffic') {
            if (in_array($action, ['deny', 'blocked', 'drop'], true)) {
                $result['activity'] = 'firewall_block';
            } elseif (in_array($action, ['accept', 'start', 'pass'], true)) {
                $result['activity'] = 'firewall_allow';
            } else {
                $result['activity'] = 'firewall_traffic';
            }
        } elseif ($type === 'event' && in_array($subtype, ['system', 'user', 'admin'], true)) {
            $description = strtolower(($fields['logdesc'] ?? '').' '.($fields['msg'] ?? '').' '.$message);
            if (preg_match('/login failed|failed login|authentication failure/', $description)) {
                $result['activity'] = 'admin_failed';
            } elseif (preg_match('/login successful|logged in|admin login/', $description)) {
                $result['activity'] = 'admin_login';
            } elseif (preg_match('/configuration|config changed|configured/', $description)) {
                $result['activity'] = 'config_change';
            } else {
                $result['activity'] = 'system_event';
            }
        } elseif ($type === 'vpn' || $subtype === 'vpn') {
            $description = strtolower(($fields['logdesc'] ?? '').' '.($fields['action'] ?? '').' '.$message);
            $result['activity'] = preg_match('/down|disconnect|tunnel-down/', $description) ? 'vpn_down' : 'vpn_event';
        } elseif ($type === 'utm' || in_array($subtype, ['ips', 'virus', 'webfilter', 'app-ctrl'], true)) {
            $result['activity'] = 'security_alert';
        } else {
            $result['activity'] = 'fortigate_event';
        }

        return $result;
    }

    /**
     * @param array{activity: ?string, peer_ip: ?string, port: ?int, actor: ?string} $result
     * @return array{activity: ?string, peer_ip: ?string, port: ?int, actor: ?string}
     */
    private function mikroTik(string $message, array $result): array
    {
        if (preg_match('/(?:login failure|failed login).*?user\\s+([^\\s]+).*?from\\s+([0-9a-f:.]+)/i', $message, $m)) {
            $result['activity'] = 'admin_failed';
            $result['actor'] = $m[1];
            $result['peer_ip'] = $this->ip($m[2]);

            return $result;
        }

        if (preg_match('/user\\s+([^\\s]+)\\s+logged in from\\s+([0-9a-f:.]+)/i', $message, $m)) {
            $result['activity'] = 'admin_login';
            $result['actor'] = $m[1];
            $result['peer_ip'] = $this->ip($m[2]);

            return $result;
        }

        if (preg_match('/(?:logged out|logged out from).*?user\\s+([^\\s]+)/i', $message, $m)) {
            $result['activity'] = 'admin_logout';
            $result['actor'] = $m[1];

            return $result;
        }

        if (preg_match('/(?:src-address=|src=)([0-9a-f:.]+)(?::(\\d+))?.*?(?:dst-address=|dst=)([0-9a-f:.]+)(?::(\\d+))?/i', $message, $m)
            || preg_match('/([0-9a-f:.]+):(\\d+)\\s*->\\s*([0-9a-f:.]+):(\\d+)/i', $message, $m)) {
            $result['peer_ip'] = $this->ip($m[1]);
            $result['port'] = $this->port($m[4] ?? null);
            $result['activity'] = preg_match('/\\b(drop|reject|blocked)\\b/i', $message) ? 'firewall_block' : 'firewall_traffic';

            return $result;
        }

        if (preg_match('/(?:interface|link).*?([A-Za-z0-9._-]+).*?\\b(up|down)\\b/i', $message, $m)) {
            $result['activity'] = strtolower($m[2]) === 'up' ? 'interface_up' : 'interface_down';

            return $result;
        }

        if (preg_match('/system,info,account/i', $message)) {
            $result['activity'] = 'account_event';
        } elseif (preg_match('/firewall,|,firewall|firewall:/i', $message)) {
            $result['activity'] = 'firewall_event';
        } elseif (preg_match('/system,.*?(warning|error)|system,(warning|error)/i', $message)) {
            $result['activity'] = 'system_event';
        }

        return $result;
    }

    private function ip(?string $value): ?string
    {
        if ($value === null || filter_var($value, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $value;
    }

    private function port(?string $value): ?int
    {
        if ($value === null || ctype_digit($value) === false) {
            return null;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    /**
     * @param array<string, string> $fields
     * @param list<string>          $keys
     */
    private function first(array $fields, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($fields[$key]) && $fields[$key] !== '') {
                return mb_substr($fields[$key], 0, 190);
            }
        }

        return null;
    }
}
