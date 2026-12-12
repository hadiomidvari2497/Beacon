<?php

namespace App\Ingest\Parsers;

/**
 * @internal helpers shared by the vendor parsers
 */
final class Support
{
    public static function ip(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value, " \t[]()'\"");

        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    public static function port(string|int|null $value): ?int
    {
        if ($value === null || $value === '' || ! ctype_digit((string) $value)) {
            return null;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    public static function text(?string $value, int $max = 190): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value, " \t\"'");

        return $value === '' ? null : mb_strcut($value, 0, $max, 'UTF-8');
    }
}
