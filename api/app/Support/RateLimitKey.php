<?php

namespace App\Support;

/**
 * Cache keys for the limiters in front of the unauthenticated code endpoints
 * (registration, support exchange) and owner recovery.
 *
 * An address is keyed by its IPv4 address, or by its IPv6 /64: one subscriber
 * line usually holds a whole /64, so per-address keys would let it rotate
 * through 2^64 budgets. An IPv4-mapped IPv6 address is keyed as its IPv4
 * address.
 *
 * A submitted code is keyed by an HMAC under APP_KEY, never by the code or its
 * plain SHA-256 (which is the stored code_hash): the `cache` table is readable
 * by clintra_app and lands in backups.
 */
final class RateLimitKey
{
    public static function address(string $prefix, ?string $ip): string
    {
        return $prefix.':ip:'.self::addressBucket($ip ?? '');
    }

    public static function secret(string $prefix, string $value): string
    {
        return $prefix.':code:'.hash_hmac('sha256', $prefix."\0".$value, (string) config('app.key'));
    }

    public static function addressBucket(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }

        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
