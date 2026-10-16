<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

/**
 * Whether a domain takes mail: an MX record, or else an A/AAAA record (the implicit MX of RFC 5321). A "null MX"
 * (RFC 7505: one exchange ".") says the domain takes no mail at all. Not final: tests replace it (like
 * HostResolver) or only its DNS lookup.
 */
class MailHost
{
    public function receivesMail(string $domain): bool
    {
        $mx = $this->lookup($domain, DNS_MX);
        if ($mx !== []) {
            return array_filter($mx, static fn (array $r): bool => trim((string) ($r['target'] ?? ''), '. ') !== '') !== [];
        }

        return $this->lookup($domain, DNS_A) !== [] || $this->lookup($domain, DNS_AAAA) !== [];
    }

    /**
     * Whether the domain has a mail exchange of its own: a non-null MX record (no A/AAAA fallback). The stricter
     * test for an address nobody saw published (ContactsTidy, own_domain_mx).
     */
    public function hasMx(string $domain): bool
    {
        return array_filter($this->lookup($domain, DNS_MX), static fn (array $r): bool => trim((string) ($r['target'] ?? ''), '. ') !== '') !== [];
    }

    /**
     * dns_get_record cannot tell a failed lookup from a missing name: both read as no record. The site of the
     * domain was read a moment before, so the resolver worked.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function lookup(string $domain, int $type): array
    {
        $records = @dns_get_record($domain, $type);

        return is_array($records) ? $records : [];
    }
}
