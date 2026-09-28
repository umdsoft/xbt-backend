<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

use Illuminate\Http\Request;

/**
 * Client IP for rate limits and the lead's IP hash.
 *
 * The platform trusts `X-Forwarded-For` from any peer (`trustProxies(at: '*')`),
 * so `$request->ip()` can be chosen by the client. nginx talks to php-fpm over
 * FastCGI and — with `real_ip_header CF-Connecting-IP` restricted to the
 * Cloudflare ranges — puts the real visitor address into `REMOTE_ADDR`, which a
 * client cannot set. See DEPLOY.md (nginx: real_ip + X-Forwarded-For overwrite).
 */
final class ClientIp
{
    public static function of(Request $request): string
    {
        $remote = $request->server('REMOTE_ADDR');

        if (is_string($remote) && filter_var($remote, FILTER_VALIDATE_IP) !== false) {
            return $remote;
        }

        return (string) ($request->ip() ?? '0.0.0.0');
    }
}
