<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Which mail provider hosts a recipient's domain, from its MX records.
 *
 * Used to hold letters to a provider that is refusing our server (for example
 * Gmail / Google Workspace after an IP reputation problem) instead of letting
 * them bounce: `outreach.send.hold_mx` lists MX host suffixes to wait for
 * ("google.com", "googlemail.com"). Empty list = nothing held.
 */
class RecipientProvider
{
    private const CACHE_SECONDS = 86400;

    public function __construct(private readonly Dns $dns) {}

    public function isHeld(string $email): bool
    {
        $suffixes = array_filter(array_map(
            static fn ($s): string => strtolower(trim((string) $s, " .\t")),
            (array) config('outreach.send.hold_mx', []),
        ));
        $domain = strtolower(substr((string) strrchr($email, '@'), 1));
        if ($suffixes === [] || $domain === '') {
            return false;
        }

        foreach ($this->mx($domain) as $host) {
            foreach ($suffixes as $suffix) {
                if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<int, string> */
    private function mx(string $domain): array
    {
        return Cache::remember('outreach:mx:'.$domain, self::CACHE_SECONDS, function () use ($domain): array {
            try {
                return $this->dns->mx($domain);
            } catch (Throwable) {
                return [];   // unknown provider: not held; the sender's own checks still apply
            }
        });
    }
}
