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

        if ($response->json('success') !== true) {
            return false;
        }

        return $this->matchesContext($response->json('action'), $response->json('hostname'));
    }

    /**
     * A token solved for another widget (action) or on another site (hostname)
     * must not pass. Production requires both to match the configuration;
     * local/testing check them only when present (Cloudflare test keys omit them).
     */
    private function matchesContext(mixed $action, mixed $hostname): bool
    {
        $strict = app()->isProduction();
        $expectedAction = (string) config('it.turnstile.action', 'lead');
        /** @var list<string> $hosts */
        $hosts = (array) config('it.turnstile.hostnames', []);

        $action = is_string($action) ? $action : '';
        if (($strict || $action !== '') && $action !== $expectedAction) {
            Log::warning('it: Turnstile action mismatch', ['action' => $action]);

            return false;
        }

        if ($strict && $hosts === []) {
            Log::error('it: IT_TURNSTILE_HOSTNAMES is not configured; rejecting lead');

            return false;
        }

        $hostname = is_string($hostname) ? strtolower($hostname) : '';
        if ($hosts !== [] && ! in_array($hostname, array_map('strtolower', $hosts), true)) {
            Log::warning('it: Turnstile hostname mismatch', ['hostname' => $hostname]);

            return false;
        }

        return true;
    }
}
