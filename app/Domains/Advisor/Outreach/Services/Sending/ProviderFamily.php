<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

/**
 * Mail providers that run several MX domains on ONE sender-reputation system:
 * when one of them refuses our server, the others refuse it too. A family is
 * one provider for the policy-block breaker and for provider holds.
 *
 * Holds stay keyed by the provider that actually refused (ProviderHolds), so
 * the dashboard and the audit trail still show which service it was.
 */
final class ProviderFamily
{
    /** family => registrable MX domains (RecipientProvider::registrable) */
    private const FAMILIES = [
        // Proofpoint enterprise and Proofpoint Essentials: both answer "554 Blocked - see https://ipcheck.proofpoint.com/".
        'proofpoint' => ['pphosted.com', 'ppe-hosted.com'],
        // Gmail / Google Workspace: aspmx.l.google.com, and aspmx2/3.googlemail.com as backups.
        'google' => ['google.com', 'googlemail.com'],
    ];

    /** The family of a provider; a provider outside the map is a family of its own. */
    public static function of(string $provider): string
    {
        foreach (self::FAMILIES as $family => $members) {
            if (in_array($provider, $members, true)) {
                return $family;
            }
        }

        return $provider;
    }
}
