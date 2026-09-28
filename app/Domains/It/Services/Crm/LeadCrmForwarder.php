<?php

declare(strict_types=1);

namespace App\Domains\It\Services\Crm;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Touch;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\CompanyService;
use App\Domains\Advisor\Outreach\Services\ContactService;
use App\Domains\Advisor\Outreach\Services\DedupeService;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Services\TouchService;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Normalize;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\Advisor\Support\AdvisorAccess;
use App\Domains\It\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Forwards one web lead into the Outreach CRM in-process (ADR-0001), using the
 * Outreach services so their invariants hold (country list, normalized domain,
 * one-way flags, contact limit, ICP rescoring, stage machine, audit trail).
 *
 *  1. Dedupe: contact e-mail, then the e-mail domain (DedupeService), then —
 *     for free-mail addresses — an exact company-name match.
 *  2. No match: create the company through CompanyService at the initial stage
 *     (`found`; stage is not writable there). An existing company at `sent`
 *     moves to `replied` via StageMachine (the inbound lead answers our
 *     letter; `sent -> replied` is allowed for the system channel).
 *  3. Upsert the contact (existing contact at that company is left as is).
 *  4. Log an inbound Touch describing the lead.
 *
 * Idempotent: a forwarded lead (crm_forwarded_at) is skipped; the Touch
 * carries the lead id, so a retry after a partial failure does not log twice.
 *
 * Outreach gap (reported, not patched here): Actor::system() cannot own a new
 * company (outreach_companies.owner_user_id is NOT NULL), so company creation
 * runs as Actor::ui(<IT_CRM_OWNER_LOGIN advisor>) and an extra system audit
 * entry `it.web_lead_forwarded` records the real provenance.
 */
final class LeadCrmForwarder
{
    public const SOURCE = 'it_portal';

    /** Lead sector -> CompanyService::INDUSTRIES. */
    private const INDUSTRY = [
        'software' => 'software',
        'bpo' => 'bpo_kpo',
        'gamedev' => 'gamedev',
        'ai' => 'software',
        'logistics_it' => 'logistics_dispatch',
        'fintech' => 'software',
        'other' => 'other',
    ];

    /** Lead team size -> employees (lower bound, conservative for ICP). */
    private const EMPLOYEES = ['1-10' => 1, '11-50' => 11, '51-200' => 51, '201-1000' => 201, '1000+' => 1000];

    /** Public mailbox providers: their domain says nothing about the company. */
    private const FREE_MAIL = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.uk', 'yahoo.co.jp', 'ymail.com', 'outlook.com',
        'hotmail.com', 'live.com', 'msn.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com', 'proton.me',
        'protonmail.com', 'pm.me', 'tutanota.com', 'gmx.de', 'gmx.net', 'gmx.com', 'web.de', 't-online.de',
        'mail.com', 'zoho.com', 'yandex.ru', 'yandex.com', 'yandex.kz', 'ya.ru', 'mail.ru', 'bk.ru', 'inbox.ru',
        'list.ru', 'internet.ru', 'rambler.ru', 'ukr.net', 'qq.com', '163.com', '126.com', 'yeah.net',
        'sina.com', 'naver.com', 'daum.net', 'hanmail.net', 'rediffmail.com', 'fastmail.com', 'hey.com',
    ];

    public function __construct(
        private readonly CompanyService $companies,
        private readonly ContactService $contacts,
        private readonly TouchService $touches,
        private readonly DedupeService $dedupe,
        private readonly StageMachine $stages,
        private readonly AuditLogger $audit,
        private readonly AdvisorAccess $advisorAccess,
    ) {}

    /**
     * @throws CrmForwardBusy when another worker is forwarding the same lead
     * @throws \Throwable on transient failures (the job retries)
     */
    public function forward(string $leadId): CrmForwardResult
    {
        $lock = Cache::lock('it:lead-forward:'.$leadId, 120);
        if (! $lock->get()) {
            throw new CrmForwardBusy('Lead '.$leadId.' is being forwarded by another worker.');
        }

        try {
            return $this->forwardLocked($leadId);
        } finally {
            $lock->release();
        }
    }

    private function forwardLocked(string $leadId): CrmForwardResult
    {
        /** @var Lead|null $lead */
        $lead = Lead::query()->find($leadId);

        if ($lead === null) {
            return CrmForwardResult::skipped('lead_not_found');
        }

        if ($lead->isForwarded()) {
            return CrmForwardResult::skipped('already_forwarded', $lead->crm_company_id);
        }

        $lead->forceFill(['crm_attempts' => (int) $lead->crm_attempts + 1])->save();

        // Leads of the same company (e-mail domain) are forwarded one at a time,
        // so two parallel jobs cannot both decide to create the same company.
        $domain = $this->companyDomain($lead->email);
        $domainLock = $domain === null ? null : Cache::lock('it:crm-company:'.$domain, 120);

        try {
            $domainLock?->block(20);
            $result = DB::connection('advisor')->transaction(fn (): CrmForwardResult => $this->push($lead));
        } catch (RuleViolation $e) {
            $this->recordError($lead, $e->reason.': '.$e->getMessage());

            if (self::isTransient($e)) {
                throw $e;
            }

            // A business rule refused the lead (country not on the target list):
            // retrying cannot help. The lead stays in the CMS with the reason.
            return CrmForwardResult::rejected($e->reason, $e->getMessage());
        } catch (CrmForwardException $e) {
            // Public mailbox without a known company, owner not configured, ...
            $this->recordError($lead, $e->reason.': '.$e->getMessage());

            return CrmForwardResult::rejected($e->reason, $e->getMessage());
        } catch (\Throwable $e) {
            // Transient (DB, lock, ...): record and let the job retry.
            $this->recordError($lead, class_basename($e).': '.$e->getMessage());

            throw $e;
        } finally {
            $domainLock?->release();
        }

        $lead->forceFill([
            'crm_forwarded_at' => now(),
            'crm_company_id' => $result->companyId,
            'crm_contact_id' => $result->contactId,
            'crm_touch_id' => $result->touchId,
            'crm_last_error' => null,
        ])->save();

        return $result;
    }

    /**
     * A DUPLICATE from CompanyService means a parallel writer inserted the same
     * domain first (unique constraint): the retry finds that company. Every
     * other rule violation is a permanent refusal.
     */
    public static function isTransient(RuleViolation $e): bool
    {
        return $e->reason === RuleViolation::DUPLICATE;
    }

    private function recordError(Lead $lead, string $message): void
    {
        $lead->forceFill(['crm_last_error' => Str::limit($message, 1000)])->save();
    }

    private function push(Lead $lead): CrmForwardResult
    {
        $system = Actor::system();
        $company = $this->findCompany($lead, $system);
        $created = false;

        if ($company === null) {
            $company = $this->createCompany($lead);
            $created = true;
        } elseif ($company->stage === Stage::SENT) {
            $locked = Company::query()->lockForUpdate()->findOrFail($company->id);
            $company = $this->stages->apply($system, $locked, Stage::REPLIED, 'inbound_web_lead');
        }

        $contactId = $this->upsertContact($lead, $company, $system);
        $touchId = $this->logTouch($lead, $company, $contactId, $system);

        $this->audit->log($system, 'it.web_lead_forwarded', 'company', $company->id, [
            'lead_id' => $lead->id,
            'company_created' => $created,
            'contact_id' => $contactId,
            'touch_id' => $touchId,
        ]);

        return CrmForwardResult::forwarded($company->id, $contactId, $touchId, $created);
    }

    private function findCompany(Lead $lead, Actor $system): ?Company
    {
        $domain = $this->companyDomain($lead->email);
        $check = $this->dedupe->check($system, $domain, $lead->email);

        foreach (['email', 'domain'] as $kind) {
            foreach ($check['matches'] as $match) {
                if (($match['match'] ?? null) === $kind && isset($match['company_id'])) {
                    return Company::query()->find($match['company_id']);
                }
            }
        }

        $name = mb_strtolower(trim($lead->company));

        return $name === ''
            ? null
            : Company::query()->whereRaw('lower(name) = ?', [$name])->orderBy('created_at')->first();
    }

    private function createCompany(Lead $lead): Company
    {
        $domain = $this->companyDomain($lead->email);
        if ($domain === null) {
            throw new CrmForwardException(
                'no_company_domain',
                'The lead uses a public mailbox and no CRM company matches its name; create the company manually.',
            );
        }

        $data = [
            'name' => Str::limit(trim($lead->company), 255, ''),
            'domain' => $domain,
            'country_code' => $lead->country,
            'employees' => self::EMPLOYEES[$lead->team_size] ?? null,
            'industry' => self::INDUSTRY[$lead->sector] ?? 'other',
            'source' => self::SOURCE,
        ];

        $validator = Validator::make($data, CompanyService::rules());
        if ($validator->fails()) {
            throw new CrmForwardException('invalid_company', (string) $validator->errors()->first());
        }

        $owner = $this->owner();

        return $this->companies->upsert(Actor::ui($owner), $validator->validated())['company'];
    }

    private function upsertContact(Lead $lead, Company $company, Actor $system): ?string
    {
        $existing = Contact::query()->where('email', $lead->email)->first();
        if ($existing !== null) {
            // Same person already known (at this company — dedupe matched it). Leave it untouched.
            return $existing->company_id === $company->id ? $existing->id : null;
        }

        $data = [
            'company_id' => $company->id,
            'full_name' => Str::limit(trim($lead->name), 255, ''),
            'email' => $lead->email,
            'email_status' => 'unknown',
            'language' => $lead->locale,
        ];

        $validator = Validator::make($data, ContactService::rules());
        if ($validator->fails()) {
            return null;
        }

        try {
            return $this->contacts->upsert($system, $validator->validated())['contact']->id;
        } catch (RuleViolation $e) {
            if ($e->reason === RuleViolation::CONTACT_LIMIT) {
                // Company already has its maximum of active contacts: keep the lead
                // as a touch only; the advisor decides who to replace.
                return null;
            }

            throw $e;
        }
    }

    private function logTouch(Lead $lead, Company $company, ?string $contactId, Actor $system): string
    {
        $marker = '(it lead '.$lead->id.')';

        $existing = Touch::query()
            ->where('company_id', $company->id)
            ->where('summary', 'like', '%'.$marker.'%')
            ->value('id');
        if ($existing !== null) {
            return (string) $existing;
        }

        $data = [
            'company_id' => $company->id,
            'contact_id' => $contactId,
            'channel' => 'other',
            'direction' => 'in',
            'summary' => Str::limit($this->summary($lead, $marker), 4000, '…'),
            'occurred_at' => $lead->created_at->toIso8601String(),
        ];

        Validator::make($data, TouchService::rules())->validate();

        return $this->touches->log($system, $data)->id;
    }

    private function summary(Lead $lead, string $marker): string
    {
        $lines = [
            'Inbound web lead from it.digital-xorazm.uz '.$marker.'.',
            sprintf(
                'Interest: %s. Sector: %s. Team size: %s. Country: %s. Language: %s.',
                $lead->interest, $lead->sector, $lead->team_size, $lead->country, $lead->locale,
            ),
            'Contact: '.$lead->name.' <'.$lead->email.'>'.($lead->phone !== null ? ', '.$lead->phone : '').'.',
        ];

        $call = $lead->call_request;
        if (is_array($call) && isset($call['date'])) {
            $lines[] = sprintf(
                'Call requested: %s %s-%s (%s).',
                $call['date'], $call['time_from'] ?? '?', $call['time_to'] ?? '?', $call['timezone'] ?? '?',
            );
        }

        if ($lead->message !== null && trim($lead->message) !== '') {
            $lines[] = 'Message: '.trim($lead->message);
        }

        return implode("\n", $lines);
    }

    /** E-mail domain usable as the company domain (null for public mailboxes). */
    private function companyDomain(string $email): ?string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return null;
        }

        $domain = Normalize::domain(substr($email, $at + 1));

        return $domain === null || in_array($domain, self::FREE_MAIL, true) ? null : $domain;
    }

    private function owner(): User
    {
        $login = (string) config('it.crm.owner_login');
        $owner = $login === '' ? null : User::query()->where('login', $login)->where('is_active', true)->first();

        if ($owner === null || ! $this->advisorAccess->can($owner, OutreachGate::MANAGE)) {
            throw new CrmForwardException(
                'crm_owner_not_configured',
                'IT_CRM_OWNER_LOGIN must name an active advisor with outreach.manage.',
            );
        }

        return $owner;
    }
}
