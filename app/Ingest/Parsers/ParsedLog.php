<?php

namespace App\Ingest\Parsers;

/**
 * Structured meaning extracted from a log message.
 *
 * activity: stable machine name (logon_failed, logon_ok, logoff, link_up, link_down,
 *           config_change, neighbor_change, acl_denied, fw_drop, fw_log, sip_auth_failed,
 *           sip_registered, sip_reachable, sip_unreachable, radius_reject, radius_accept)
 * actor:    the user name, or the interface for link events
 * peerIp:   the remote address involved (login source, neighbor, attacker)
 */
final readonly class ParsedLog
{
    public function __construct(
        public string $activity,
        public ?string $actor = null,
        public ?string $peerIp = null,
        public ?int $port = null,
    ) {}
}
