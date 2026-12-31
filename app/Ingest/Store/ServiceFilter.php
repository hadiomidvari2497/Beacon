<?php

namespace App\Ingest\Store;

/**
 * A service (SSH, Telnet, ...) is recognised by its activity name or by its service port.
 */
final class ServiceFilter
{
    private const SERVICES = [
        'ssh' => [['ssh_logon', 'ssh_failed', 'ssh_logoff', 'ssh_lockout'], [22]],
        'telnet' => [[], [23]],
        'rdp' => [['rdp_auth', 'rdp_connect', 'rdp_session', 'rdp_logon', 'rdp_failed', 'rdp_reconnect', 'rdp_disconnect', 'rdp_logoff'], [3389]],
        'web' => [['web_access'], [80, 443, 8080, 8443]],
        'winbox' => [[], [8291]],
        'vpn' => [['vpn_event', 'vpn_down'], []],
        'sip' => [['sip_auth_failed', 'sip_registered', 'sip_reachable', 'sip_unreachable'], []],
        'firewall' => [['fw_log', 'fw_drop', 'acl_denied'], []],
    ];

    public static function apply(mixed $query, string $service): void
    {
        [$activities, $ports] = self::SERVICES[$service];

        $query->where(function ($group) use ($activities, $ports): void {
            $group->whereIn('activity', $activities)->orWhereIn('port', $ports);
        });
    }
}
