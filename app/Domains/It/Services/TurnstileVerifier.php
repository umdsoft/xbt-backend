<?php

declare(strict_types=1);

namespace App\Domains\It\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Server-side Cloudflare Turnstile check (siteverify). Fails closed: a missing
 * secret, a network error or a non-success answer all reject the token.
 */
final class TurnstileVerifier
{
    public function verify(string $token, ?string $ip): bool
    {
        $secret = (string) config('it.turnstile.secret');

        if ($secret === '') {
            Log::error('it: IT_TURNSTILE_SECRET is not configured; rejecting lead');

            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout((int) config('it.turnstile.timeout', 5))
                ->post((string) config('it.turnstile.verify_url'), array_filter([
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ip,
                ]));
        } catch (\Throwable $e) {
            Log::warning('it: Turnstile verification request failed', ['error' => $e->getMessage()]);

            return false;
        }

        if (! $response->successful()) {
            Log::warning('it: Turnstile answered HTTP '.$response->status());

            return false;
        }

        return $response->json('success') === true;
    }
}
