<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;

/**
 * A `clear` the system decided holds only for the names it compared (review fix round 1, I3). When a lead's CRM
 * name, brand name or domain label changes after a system clear, the lead goes back to `unchecked` (audited as
 * company.sanctions_reopened) and the pipeline screens it again. A person's `clear` (the last
 * company.sanctions_checked was not the system's) and any `hit` are never touched.
 *
 * Called after the change is saved, inside the writer's transaction: CompanyService (a rename) and FactsStep (a
 * new brand name). The only writer of sanctions_status besides SanctionsService::mark, and it only ever writes
 * `unchecked`.
 */
final class SanctionsReopener
{
    public const REOPENED = 'company.sanctions_reopened';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return bool the lead was reopened */
    public function recheck(Actor $actor, Company $company): bool
    {
        if ($company->sanctions_status !== 'clear') {
            return false;
        }
        $checks = fn () => AuditEntry::query()->where('entity', 'company')->where('entity_id', $company->id)
            ->where('action', 'company.sanctions_checked');
        $check = $checks()->where('actor', 'system')->orderByDesc('created_at')->first();
        // No system check, or a person checked at the same time or later: the decision is a person's.
        if ($check === null || $checks()->where('actor', '!=', 'system')->where('created_at', '>=', $check->created_at?->toIso8601String())->exists()) {
            return false;
        }
        $then = $check->payload_json['screened'] ?? null;
        $now = SanctionsNames::available() ? self::screened($company) : null;
        if (is_array($then) && $now !== null && self::keys($then) === self::keys($now)) {
            return false;
        }

        $previous = $company->sanctions_source;
        $company->forceFill(['sanctions_status' => 'unchecked', 'sanctions_checked_at' => null, 'sanctions_source' => null])->save();
        $this->audit->log($actor, self::REOPENED, 'company', $company->id, [
            'from' => 'clear', 'to' => 'unchecked', 'reason' => 'the screened names changed after the automatic clear',
            'previous_source' => $previous, 'screened_then' => $then, 'screened_now' => $now,
        ]);

        return true;
    }

    /** @return list<array{kind: string, name: string}> */
    private static function screened(Company $company): array
    {
        $brand = is_array($company->facts) && is_string($company->facts['brand_name'] ?? null) ? $company->facts['brand_name'] : '';

        return SanctionsMatcher::screenedNames((string) $company->name, $brand, (string) $company->domain);
    }

    /**
     * @param  array<int, mixed>  $screened
     * @return list<string>
     */
    private static function keys(array $screened): array
    {
        $keys = array_map(static fn ($s): string => is_array($s) ? ($s['kind'] ?? '').':'.($s['name'] ?? '') : '', $screened);
        sort($keys);

        return array_values(array_unique($keys));
    }
}
