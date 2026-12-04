<?php

namespace App\Support;

use RuntimeException;

final class TrustedProxyConfiguration
{
    public static function isExplicit(mixed $proxies): bool
    {
        if (! is_array($proxies)) {
            return false;
        }

        foreach ($proxies as $proxy) {
            if (! is_string($proxy)) {
                return false;
            }
            $parts = explode('/', $proxy, 2);
            $maximum = str_contains($parts[0], ':') ? 128 : 32;
            if (! filter_var($parts[0], FILTER_VALIDATE_IP)
                || (isset($parts[1]) && (! ctype_digit($parts[1]) || (int) $parts[1] > $maximum))) {
                return false;
            }
        }

        return true;
    }

    public static function assertExplicit(mixed $proxies): void
    {
        if (! self::isExplicit($proxies)) {
            throw new RuntimeException('Trusted proxies must be explicit IP addresses or CIDRs.');
        }
    }
}
