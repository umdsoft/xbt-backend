<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Which mail provider hosts a recipient's domain, from its MX records, and
 * whether letters to it must wait right now:
 *  - `outreach.send.hold_mx`: MX host suffixes held by configuration
 *    (e.g. "google.com,googlemail.com" while Gmail refuses our IP);
 *  - ProviderHolds: providers that sent us a policy bounce in the last 24 h.
 *
 * The provider of a domain is the registrable part of its most preferred MX
 * host ("aspmx.l.google.com" -> google.com, "x.mail.protection.outlook.com" ->
 * outlook.com); a domain without MX is its own provider.
 */
class RecipientProvider
{
    private const CACHE_SECONDS = 86400;

    /** Cached MX lists, most preferred first (the older "outreach:mx:" lists kept the resolver's order). */
    private const CACHE_PREFIX = 'outreach:mx-by-preference:';

    /** Second-level labels under a country TLD that are not registrable on their own (com.tr, co.uk, ...). */
    private const SHARED_SECOND_LEVEL = ['co', 'com', 'net', 'org', 'gov', 'edu', 'ac', 'or', 'ne', 'gen', 'biz'];

    public function __construct(
        private readonly Dns $dns,
        private readonly ProviderHolds $holds,
    ) {}

    public function isHeld(string $email): bool
    {
        $domain = self::domainOf($email);
        if ($domain === '') {
            return false;
        }

        $suffixes = array_filter(array_map(
            static fn ($s): string => strtolower(trim((string) $s, " .\t")),
            (array) config('outreach.send.hold_mx', []),
        ));
        foreach ($suffixes === [] ? [] : $this->mx($domain) as $host) {
            foreach ($suffixes as $suffix) {
                if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                    return true;
                }
            }
        }

        return $this->holds->active(now()) !== [] && $this->holds->isHeld($this->providerOf($email), now());
    }

    public function providerOf(string $email): string
    {
        $domain = self::domainOf($email);
        $host = $this->mx($domain)[0] ?? $domain;

        return self::registrable($host);
    }

    /**
     * The provider that refused a letter. A DSN names the host that answered
     * (Remote-MTA): when it is one of the recipient domain's MX hosts (e.g. a
     * backup MX refused while the preferred one was down), its provider is the
     * one refusing us. Any other host (a relay, a forged value) is not trusted
     * and the domain's own provider stands.
     */
    public function providerThatRefused(string $email, ?string $remoteHost): string
    {
        $host = strtolower(rtrim((string) $remoteHost, '.'));

        return $host !== '' && in_array($host, $this->mx(self::domainOf($email)), true)
            ? self::registrable($host)
            : $this->providerOf($email);
    }

    public static function registrable(string $host): string
    {
        $labels = explode('.', strtolower(trim($host, '.')));
        $n = count($labels);
        if ($n <= 2) {
            return implode('.', $labels);
        }
        $take = strlen($labels[$n - 1]) === 2 && in_array($labels[$n - 2], self::SHARED_SECOND_LEVEL, true) ? 3 : 2;

        return implode('.', array_slice($labels, -$take));
    }

    private static function domainOf(string $email): string
    {
        return strtolower(substr((string) strrchr($email, '@'), 1));
    }

    /** @return array<int, string> */
    private function mx(string $domain): array
    {
        if ($domain === '') {
            return [];
        }

        return Cache::remember(self::CACHE_PREFIX.$domain, self::CACHE_SECONDS, function () use ($domain): array {
            try {
                return $this->dns->mx($domain);
            } catch (Throwable) {
                return [];   // unknown provider: the domain stands for itself
            }
        });
    }
}
