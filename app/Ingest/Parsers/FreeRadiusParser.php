<?php

namespace App\Ingest\Parsers;

/**
 * FreeRADIUS authentication log lines ("Auth: (12) Login incorrect ...: [user] (from client NAS port 0)").
 */
final class FreeRadiusParser implements LogParser
{
    public function parse(string $message, ?string $appName = null): ?ParsedLog
    {
        if (preg_match('/(Login incorrect|Login OK|Invalid user|Rejected)\b.*?\[([^\]\/]*)/i', $message, $m) !== 1) {
            return null;
        }

        $user = Support::text($m[2]);
        $accepted = strcasecmp($m[1], 'Login OK') === 0;

        // The client is a NAS name in the log; its calling station id is not an IP, so there is no peer address.
        return new ParsedLog($accepted ? 'radius_accept' : 'radius_reject', $user);
    }
}
