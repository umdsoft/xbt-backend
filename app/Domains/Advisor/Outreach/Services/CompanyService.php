<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Country;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsReopener;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\Normalize;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\Advisor\Support\AdvisorAccess;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Create/update leads (upsert by normalized domain), used by both the UI and
 * the MCP `upsert_company` tool.
 *
 * Rules enforced here, not in callers:
 *  - excluded or unknown country -> rejected; a blocked country (Support\BlockedCountries) too, on create and on
 *    an update that sends it; moving a lead out of a blocked country is a correction only a viloyat advisor makes
 *    in the web UI, audited as company.country_corrected;
 *  - a domain owned by another advisor -> duplicate, owner name only;
 *  - icp_score / tier are recomputed on every write, never taken from input;
 *  - stage and owner are not writable here (StageMachine / reassignOwner);
 *  - sanctions_status is never written here (review fix round 1, I4): an upsert carrying it is refused
 *    (sanctions_read_only); it changes only through SanctionsService::mark (applySanctionsStatus) and the
 *    system reset of SanctionsReopener. `hit` is irreversible and moves the lead to blocked_sanctions.
 */
final class CompanyService
{
    public const INDUSTRIES = [...IcpScorer::TARGET_INDUSTRIES, IcpScorer::GENERAL_INDUSTRY, 'other'];

    public const CLIENT_REGIONS = ['us', 'eu', 'uk', 'cis', 'mena', 'asia', 'other'];

    public const SANCTIONS = ['unchecked', 'clear', 'hit'];

    private const WRITABLE = [
        'name', 'country_code', 'region_city', 'employees', 'industry', 'has_offshore_center',
        'open_roles_6m', 'client_regions', 'languages', 'source',
        'export_contract_usd', 'parent_revenue_usd',
    ];

    public function __construct(
        private readonly OutreachGate $gate,
        private readonly IcpScorer $scorer,
        private readonly StageMachine $stages,
        private readonly DedupeService $dedupe,
        private readonly AuditLogger $audit,
        private readonly AdvisorAccess $access,
        private readonly SanctionsReopener $sanctionsReopener,
    ) {}

    /**
     * Shape validation shared by the REST controller and the MCP tool.
     *
     * @return array<string, mixed>
     */
    public static function rules(bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:255'],
            'domain' => ['required', 'string', 'max:255'],
            'country_code' => [$req, 'string', 'size:2'],
            'region_city' => ['nullable', 'string', 'max:120'],
            'employees' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'industry' => ['nullable', Rule::in(self::INDUSTRIES)],
            'has_offshore_center' => ['nullable', 'boolean'],
            'open_roles_6m' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'client_regions' => ['nullable', 'array', 'max:10'],
            'client_regions.*' => [Rule::in(self::CLIENT_REGIONS)],
            'languages' => ['nullable', 'array', 'max:10'],
            'languages.*' => ['string', 'regex:/^[a-z]{2}$/'],
            'source' => ['nullable', 'string', 'max:255'],
            'export_contract_usd' => ['nullable', 'integer', 'min:0'],
            'parent_revenue_usd' => ['nullable', 'integer', 'min:0'],
            // Never written by an upsert: kept in the rules only so that upsert() can refuse it with a clear reason.
            'sanctions_status' => ['sometimes'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  already shape-validated
     * @return array{company: Company, created: bool}
     */
    public function upsert(Actor $actor, array $data): array
    {
        $this->gate->require($actor, OutreachGate::MANAGE);
        if (array_key_exists('sanctions_status', $data)) {
            throw new RuleViolation(
                RuleViolation::SANCTIONS_READ_ONLY,
                'Санкция ҳолати бу ерда белгиланмайди: компания карточкасидаги «Санкция текшируви» орқали (MCP: mark_sanctions).',
            );
        }

        $domain = Normalize::domain((string) ($data['domain'] ?? ''));
        if ($domain === null) {
            throw new RuleViolation(RuleViolation::INVALID_DOMAIN, 'Домен нотўғри.');
        }

        $fields = array_intersect_key($data, array_flip(self::WRITABLE));
        if (isset($fields['country_code'])) {
            $fields['country_code'] = strtoupper((string) $fields['country_code']);
            $this->assertCountryAllowed($fields['country_code']);
        }

        try {
            return DB::connection('advisor')->transaction(
                fn (): array => $this->write($actor, $domain, $fields),
            );
        } catch (UniqueConstraintViolationException) {
            // Lost an insert race for the same domain: report it like any duplicate.
            $existing = Company::query()->where('domain', $domain)->firstOrFail();
            throw $this->duplicate($actor, $existing);
        }
    }

    /** viloyat only: hand a lead to another advisor. */
    public function reassignOwner(Actor $actor, string $companyId, string $newOwnerId): Company
    {
        if (! $this->gate->actorSeesAll($actor) || $actor->via !== Stage::VIA_UI) {
            throw new RuleViolation(RuleViolation::FORBIDDEN, 'Масъулни фақат вилоят маслаҳатчиси алмаштиради.');
        }

        $owner = User::query()->find($newOwnerId);
        if ($owner === null || ! $this->access->can($owner, OutreachGate::MANAGE)) {
            throw new RuleViolation(RuleViolation::NOT_FOUND, 'Бундай маслаҳатчи топилмади.');
        }

        return DB::connection('advisor')->transaction(function () use ($actor, $companyId, $newOwnerId): Company {
            $company = $this->gate->company($actor, $companyId, lock: true);
            $from = $company->owner_user_id;
            $company->forceFill(['owner_user_id' => $newOwnerId])->save();
            $this->audit->log($actor, 'company.owner_changed', 'company', $company->id, ['from' => $from, 'to' => $newOwnerId]);

            return $company;
        });
    }

    /**
     * Only for SanctionsService::mark, inside its transaction with the row locked: the one way a status reaches
     * `clear` or `hit`. `hit` is irreversible, blocks the lead (blocked_sanctions) and zeroes the ICP score.
     */
    public function applySanctionsStatus(Actor $actor, Company $company, string $status): Company
    {
        $wasHit = $company->sanctions_status === 'hit';
        if ($wasHit && $status !== 'hit') {
            throw new RuleViolation(RuleViolation::IRREVERSIBLE, 'Санкция белгиси олиб ташланмайди.');
        }
        $company->forceFill(['sanctions_status' => $status])->save();
        $this->audit->log($actor, 'company.updated', 'company', $company->id, ['fields' => ['sanctions_status']]);
        if (! $wasHit && $status === 'hit') {
            $this->stages->apply($actor, $company, Stage::BLOCKED_SANCTIONS, 'sanctions_hit');
        }
        if ($status === 'clear' && $company->stage === Stage::SANCTIONS_REVIEW) {
            // The person decided (audited as company.sanctions_checked); the system puts the lead back in line.
            $this->stages->apply(Actor::system(), $company, Stage::VERIFIED, 'sanctions_cleared');
        }

        return $this->rescore($company);
    }

    /** Recompute and persist the ICP score. Call inside the caller's transaction. */
    public function rescore(Company $company): Company
    {
        $result = $this->scorer->score($company, $company->contacts()->get());
        $company->forceFill(['icp_score' => $result['score'], 'tier' => $result['tier']]);
        if ($company->isDirty()) {
            $company->save();
        }

        return $company;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{company: Company, created: bool}
     */
    private function write(Actor $actor, string $domain, array $fields): array
    {
        $company = Company::query()->where('domain', $domain)->lockForUpdate()->first();

        if ($company !== null && ! $this->gate->canAccess($actor, $company)) {
            throw $this->duplicate($actor, $company);
        }

        $corrected = $company !== null ? $this->blockedCountryCorrection($actor, $company, $fields) : null;

        if ($company === null) {
            foreach (['name', 'country_code'] as $required) {
                if (! isset($fields[$required])) {
                    throw new RuleViolation(RuleViolation::INVALID_INPUT, "«{$required}» майдони шарт.", ['field' => $required]);
                }
            }
            $company = new Company(['domain' => $domain, 'stage' => Stage::FOUND, 'sanctions_status' => 'unchecked']);
            $company->forceFill([
                'owner_user_id' => $actor->userId(),
                'created_by' => $actor->userId(),
                'created_via' => $actor->via,
                'stage_changed_at' => now(),
            ]);
        }

        $created = ! $company->exists;
        $company->fill($fields);
        $changes = $created ? [] : array_keys($company->getDirty());
        $company->save();

        $this->audit->log($actor, $created ? 'company.created' : 'company.updated', 'company', $company->id, $created
            ? ['domain' => $domain, 'country_code' => $company->country_code, 'name' => $company->name]
            : ['fields' => $changes]);
        if ($corrected !== null) {
            $this->audit->log($actor, 'company.country_corrected', 'company', $company->id, [
                'from' => $corrected, 'to' => $company->country_code, 'reason' => 'blocked_country_corrected',
            ]);
        }

        if (in_array('name', $changes, true)) {
            $this->sanctionsReopener->recheck($actor, $company); // a system clear held only for the old name
        }

        return ['company' => $this->rescore($company), 'created' => $created];
    }

    /**
     * A lead stored under a blocked country moves to another country only as a correction by a viloyat advisor in the
     * web UI (a company recorded under the wrong country); MCP, district advisors and the system get the blocked-country
     * refusal, so hunting can never bring a blocked company back by re-declaring its country.
     *
     * @param  array<string, mixed>  $fields
     * @return string|null the blocked country it leaves (to audit the correction), or null when this is no such move
     */
    private function blockedCountryCorrection(Actor $actor, Company $company, array $fields): ?string
    {
        $from = (string) $company->country_code;
        if (! isset($fields['country_code']) || $fields['country_code'] === $from || ! BlockedCountries::blocks($from)) {
            return null;
        }
        if ($actor->via !== Stage::VIA_UI || ! $this->gate->actorSeesAll($actor)) {
            throw new RuleViolation(
                RuleViolation::COUNTRY_BLOCKED,
                BlockedCountries::refusal($from),
                ['country_code' => $from, 'requested' => $fields['country_code']],
            );
        }

        return $from;
    }

    private function assertCountryAllowed(string $code): void
    {
        // Checked first: refused even when the country is not recorded (owner decision 2026-10-02).
        if (BlockedCountries::blocks($code)) {
            throw new RuleViolation(RuleViolation::COUNTRY_BLOCKED, BlockedCountries::refusal($code), ['country_code' => $code]);
        }

        $country = Country::query()->find($code);

        if ($country === null) {
            throw new RuleViolation(RuleViolation::COUNTRY_UNKNOWN, "«{$code}» мақсадли давлатлар рўйхатида йўқ.", ['country_code' => $code]);
        }

        if ($country->excluded) {
            throw new RuleViolation(
                RuleViolation::COUNTRY_EXCLUDED,
                "«{$country->name}» истисно қилинган давлат: {$country->excluded_reason}",
                ['country_code' => $code, 'excluded_reason' => $country->excluded_reason],
            );
        }
    }

    private function duplicate(Actor $actor, Company $company): RuleViolation
    {
        $info = $this->dedupe->describe($actor, $company);

        return new RuleViolation(
            RuleViolation::DUPLICATE,
            'Бу компания аллақачон бор (масъул: '.($info['owner_name'] ?? '—').').',
            $info,
        );
    }
}
