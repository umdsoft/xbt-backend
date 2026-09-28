<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

/**
 * Client IPs are stored and rate-limited only as HMAC-SHA256(ip, app key):
 * stable enough to count requests, useless without the key.
 */
final class IpHasher
{
    public static function hash(?string $ip): string
    {
        return hash_hmac('sha256', (string) $ip, (string) config('app.key'));
    }
}
