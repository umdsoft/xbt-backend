<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

/**
 * The real sender printed under every letter (SPEC §4.3), from
 * config('outreach.send.identity') / OUTREACH_SENDER_*.
 *
 * Only configured values are ever shown: a missing field is left out, never
 * replaced by a placeholder. Organization and address have factual defaults
 * (the regional government and its seat), nothing else is invented.
 *
 * Live sending requires name, title, organization and address; with the
 * defaults that means OUTREACH_SENDER_NAME and OUTREACH_SENDER_TITLE.
 */
final class SenderIdentity
{
    public const DEFAULT_ORGANIZATION = 'Khorezm Regional Government';

    public const DEFAULT_ADDRESS = 'Urgench, Khorezm Region, Uzbekistan';

    /** Fields a live letter must carry => the .env key that sets it. */
    public const REQUIRED_FOR_LIVE = [
        'name' => 'OUTREACH_SENDER_NAME',
        'title' => 'OUTREACH_SENDER_TITLE',
        'organization' => 'OUTREACH_SENDER_ORG',
        'address' => 'OUTREACH_SENDER_ADDRESS',
    ];

    private const KEYS = ['name', 'title', 'organization', 'office', 'address', 'phone', 'website'];

    /** @return array{name: string, title: string, organization: string, office: string, address: string, phone: string, website: string} */
    public static function current(): array
    {
        $configured = (array) config('outreach.send.identity');
        $id = [];
        foreach (self::KEYS as $key) {
            $id[$key] = trim((string) ($configured[$key] ?? ''));
        }

        $id['organization'] = $id['organization'] !== '' ? $id['organization'] : self::DEFAULT_ORGANIZATION;
        $id['address'] = $id['address'] !== '' ? $id['address'] : self::DEFAULT_ADDRESS;
        $id['website'] = self::website($id['website']);

        return $id;
    }

    /** @return array<int, string> .env keys that still have to be set before live sending */
    public static function missingForLive(): array
    {
        $id = self::current();

        return array_values(array_filter(self::REQUIRED_FOR_LIVE, fn (string $env, string $key): bool => $id[$key] === '', ARRAY_FILTER_USE_BOTH));
    }

    /** Display name in From / Reply-To: the person if configured, otherwise the organization. */
    public static function fromName(): string
    {
        $id = self::current();

        return $id['name'] !== '' ? $id['name'] : $id['organization'];
    }

    /** An http(s) URL with a host, or '' (a bare "example.uz" gets https://). */
    private static function website(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $url = preg_match('~^https?://~i', $value) ? $value : 'https://'.$value;

        // Valid URL and no userinfo ("user@host") in the authority.
        return filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('~^https?://[^/?#@]+(?:[/?#]|$)~i', $url) === 1 ? $url : '';
    }
}
