<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Tidy;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\ContactService;
use App\Domains\Advisor\Outreach\Services\Pipeline\Canary;
use App\Domains\Advisor\Outreach\Services\Pipeline\PageStatus;
use App\Domains\Advisor\Outreach\Services\Pipeline\SiteRead;
use App\Domains\Advisor\Outreach\Services\Pipeline\SiteUnreachable;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The nightly tidy of «Топилди» (owner decision 2026-09-30, command outreach:contacts-tidy): a lead in «Топилди» for
 * at least MIN_AGE_DAYS that still has no active contact with a verified email gets one from its own website, or is
 * archived as closed_no_contact. A lead reopened from closed_no_contact by a person or by a verified contact is never
 * archived by the tidy again; one reopened by `--reopen-since` (a bulk undo) waits 3 days and is read again.
 *
 *  - An address found (ContactFinder) is recorded as a "<Mailbox> team" contact with a verified email; the lead stays
 *    found and the pipeline's verify step takes it on. The page it came from is in the audit (contact.found_on_site).
 *  - Only a site that was looked at can be "nothing found": a readable site without an address the CRM may record is
 *    no_email_on_site; 404/410, not HTML, a thin page without an address or a rules refusal is no_site; a home page
 *    redirecting to another domain is site_moved (target host audited).
 *  - "Could not look" (unreachable, blocked with 401/403/429/451, a name that does not resolve, a host on non-public
 *    addresses only) is not decided on one night: each night is audited (company.tidy_unread) and the lead is
 *    archived only on its UNREAD_NIGHTS-th such night since its last stage change, as site_unreachable, site_blocked
 *    or no_dns after the cause of that night.
 *  - UnreadStreak guards against a cause on our side (network, DNS, a CDN refusing us): it holds such leads, writes
 *    them only on evidence that came after them, and stops the run before a streak is written.
 *  - Every archive is audited twice: company.stage_changed (StageMachine, the reason) and company.tidy_archived (the
 *    reason and its precise cause: status, HTTP status, target host, nights), which `--reopen-since` undoes by.
 *  - An unverified address of the lead itself (unknown status, active) on the company's own domain or a subdomain is
 *    verified (contact.verified, owner request 2026-10-16): without reading the site when its domain has an MX record
 *    (own_domain_mx, switch outreach.tidy.verify_own_domain), or when the site publishes it (published_on_own_site).
 *    Free-mail and foreign domains, another lead's address or an invalid one are never verified this way.
 *  - `run(..., ignoreAge: true)` (`--now`) also takes leads younger than MIN_AGE_DAYS for that run; such a young lead
 *    is archived only when its site was read and shows no email (no_email_on_site). Every unsure case (no site, a
 *    moved, unreachable, blocked or unresolvable site) leaves it in found and counts no night.
 *  - A lead whose address cannot be recorded, or that changed during the run, is skipped; a person decides.
 *  - One lead's unexpected error is reported and the run goes on.
 * Every write is the system's, through ContactService and StageMachine, audited. Nothing is drafted, approved or sent.
 */
final class ContactsTidy
{
    public const MIN_AGE_DAYS = 3;

    /** Nights a site could not be looked at before the lead is archived. */
    public const UNREAD_NIGHTS = 3;

    /** Nights are counted in the zone the command is scheduled in. */
    public const TIMEZONE = 'Asia/Tashkent';

    /** Archive reasons (TidySummary::ARCHIVE_REASONS). */
    public const NO_EMAIL = 'no_email_on_site';

    public const NO_SITE = 'no_site';

    public const SITE_MOVED = 'site_moved';

    public const SITE_UNREACHABLE = 'site_unreachable';

    public const SITE_BLOCKED = 'site_blocked';

    public const NO_DNS = 'no_dns';

    /** Outcomes of one lead besides the archive reasons. */
    public const EMAIL = 'email';

    public const UNREACHABLE = 'unreachable';

    public const BLOCKED = 'blocked';

    public const NO_DNS_WAITING = 'no_dns_waiting';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    /** Audit action of every tidy archive, with its precise cause. */
    public const ARCHIVED_AUDIT = 'company.tidy_archived';

    private const UNREAD_AUDIT = 'company.tidy_unread';

    /** Untrusted strings (page URLs, errors) are cut to this length in audits. */
    private const AUDIT_TEXT = 300;

    /** Why an address of the lead was verified (contact.verified). */
    public const VERIFIED_PUBLISHED = 'published_on_own_site';

    public const VERIFIED_OWN_DOMAIN_MX = 'own_domain_mx';

    /** Mail providers anyone can sign up at: such an address never says the company runs it. */
    private const FREE_MAIL = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.jp', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
        'icloud.com', 'me.com', 'aol.com', 'gmx.de', 'gmx.net', 'web.de', 'mail.ru', 'yandex.ru', 'yandex.com',
        'proton.me', 'protonmail.com', 'zoho.com', 'qq.com', '163.com', '126.com', 'naver.com', 'daum.net',
    ];

    /** This run also takes leads younger than MIN_AGE_DAYS (`--now`); set by run() for its duration only. */
    private bool $ignoreAge = false;

    public function __construct(
        private readonly ContactFinder $finder,
        private readonly ContactService $contacts,
        private readonly StageMachine $stages,
        private readonly AuditLogger $audit,
        private readonly Canary $canary,
        private readonly MailHost $mail,
    ) {}

    /**
     * «Топилди» leads in that stage for MIN_AGE_DAYS, without an active contact that has a verified, non-empty
     * email, and never moved out of closed_no_contact before except by `--reopen-since` (a reopen by a person or by a
     * verified contact is a decision the tidy does not undo; a bulk undo of a bad night is not).
     *
     * The age is counted from stage_changed_at, or from created_at for rows without one. Each column is compared
     * on its own, never coalesced: created_at is a naive UTC timestamp and stage_changed_at a timestamptz, and a
     * coalesce would read created_at in the session zone (Asia/Tashkent), 5 hours early.
     *
     * @return Builder<Company>
     */
    public function eligible(Carbon $now, bool $ignoreAge = false): Builder
    {
        return Company::query()
            ->where('stage', Stage::FOUND)
            // A blocked country's lead is archived as closed_restricted, not searched (owner decision 2026-10-02).
            ->whereNotIn('country_code', BlockedCountries::all())
            ->when(! $ignoreAge, fn (Builder $q) => self::oldEnough($q, $now))
            ->whereDoesntHave('contacts', fn (Builder $c) => $c->active()->withVerifiedEmail())
            ->whereNotExists(fn ($audit) => $audit->from('outreach_audit_log as reopened')
                ->where('reopened.entity', 'company')
                ->whereRaw('reopened.entity_id = outreach_companies.id::text')
                ->where('reopened.action', 'company.stage_changed')
                ->whereRaw("reopened.payload_json->>'from' = ?", [Stage::CLOSED_NO_CONTACT])
                ->whereRaw("reopened.payload_json->>'to' = ?", [Stage::FOUND])
                // A bulk undo of a bad night is no decision about the lead: it waits 3 days and is read again.
                ->whereRaw("coalesce(reopened.payload_json->>'reason', '') <> ?", [TidyReopener::REASON]));
    }

    /**
     * In «Топилди» for MIN_AGE_DAYS: stage_changed_at, or created_at for rows without one (see eligible()).
     *
     * @param  Builder<Company>  $query
     * @return Builder<Company>
     */
    private static function oldEnough(Builder $query, Carbon $now): Builder
    {
        $cutoff = (new Company)->fromDateTime($now->copy()->subDays(self::MIN_AGE_DAYS));

        return $query->where(fn (Builder $q) => $q->where('stage_changed_at', '<=', $cutoff)
            ->orWhere(fn (Builder $q) => $q->whereNull('stage_changed_at')->where('created_at', '<=', $cutoff)));
    }

    /**
     * @param  int  $batch  at most this many leads, best ICP score first; the rest wait for the next night
     * @param  Carbon  $until  no lead is started after this moment
     * @param  bool  $ignoreAge  `--now`: also leads younger than MIN_AGE_DAYS, archived only on a readable site without an email
     */
    public function run(int $batch, Carbon $until, bool $ignoreAge = false): TidySummary
    {
        $this->ignoreAge = $ignoreAge;
        try {
            return $this->runLeads($batch, $until);
        } finally {
            $this->ignoreAge = false;
        }
    }

    private function runLeads(int $batch, Carbon $until): TidySummary
    {
        $outcomes = [
            self::EMAIL, ...TidySummary::ARCHIVE_REASONS, self::UNREACHABLE, self::BLOCKED, self::NO_DNS_WAITING, self::SKIPPED, self::FAILED,
        ];
        $counts = array_fill_keys($outcomes, 0);
        $streak = new UnreadStreak($this->writeUnread(...), $this->canary->answers(...));
        $stopped = null;
        $leads = $this->eligible(Carbon::now(), $this->ignoreAge)
            ->orderByRaw('icp_score desc nulls last')->orderBy('created_at')->orderBy('id')
            ->limit(max(1, $batch))->get();

        foreach ($leads as $company) {
            if (Carbon::now()->greaterThanOrEqualTo($until)) {
                $stopped = TidySummary::STOPPED_TIME;

                break;
            }
            foreach ($this->tidyOne($company, $streak) as $outcome) {
                $counts[$outcome]++;
            }
            if ($streak->stopped() !== null) {
                break;
            }
        }
        if ($streak->stopped() === null) {
            foreach ($streak->finish() as $outcome) {
                $counts[$outcome]++;
            }
        }
        if ($streak->stopped() !== null) {
            $stopped = $streak->stopped();
            Log::warning('outreach.tidy.stopped', [
                'cause' => $stopped,
                'note' => 'sites in a row could not be read and the cause may be ours: the held leads were left as they are',
            ]);
        }

        return new TidySummary(
            $counts[self::EMAIL],
            array_intersect_key($counts, array_flip(TidySummary::ARCHIVE_REASONS)),
            $counts[self::UNREACHABLE],
            $counts[self::BLOCKED],
            $counts[self::NO_DNS_WAITING],
            $counts[self::SKIPPED],
            $counts[self::FAILED],
            $stopped,
        );
    }

    /** @return array<int, string> the outcomes of this lead and of the held leads its answer settled */
    private function tidyOne(Company $company, UnreadStreak $streak): array
    {
        $young = false;
        try {
            $young = $this->isYoung($company);
            [$outcome, $answered] = $this->tidy($company, $young);
        } catch (SiteUnreachable $e) {
            if ($young) {
                return [$this->skipped($company, 'young_unread')];
            }
            [$outcome, $answered] = [new Unread(Unread::UNREACHABLE, ['error' => mb_substr($e->getMessage(), 0, self::AUDIT_TEXT)]), false];
        } catch (Throwable $e) {
            report($e); // one bad lead (a bug, a DB error) must not stop the run

            return [self::FAILED];
        }
        if ($outcome instanceof Unread) {
            return $streak->failed($company, $outcome);
        }

        // Only a site whose server answered us shows our network and DNS work (not a refusal that made no request).
        return $answered ? [$outcome, ...$streak->answered()] : [$outcome];
    }

    /**
     * @return array{0: string|Unread, 1: bool} an outcome (EMAIL, SKIPPED or an archive reason) or a site not looked
     *                                          at tonight, and whether the site's server answered us over HTTP
     *
     * @throws SiteUnreachable
     */
    private function tidy(Company $company, bool $young): array
    {
        $own = $this->ownDomainAddress($company);
        if ($own !== null) {
            return [$this->verify($company, $own, self::VERIFIED_OWN_DOMAIN_MX) ? self::EMAIL : self::SKIPPED, false];
        }

        $result = $this->finder->find((string) $company->domain);
        $site = $result->site;
        $unsure = fn (string $why): string => $this->skipped($company, $why);   // a young lead (--now) is never archived on doubt

        return [match (true) {
            $young && in_array($site->status, [PageStatus::NoDns, PageStatus::NonPublic, PageStatus::Blocked], true) => $unsure('young_unread'),
            $site->status === PageStatus::NoDns => new Unread(Unread::NO_DNS, $site->details()),
            $site->status === PageStatus::NonPublic => new Unread(Unread::NON_PUBLIC, $site->details()),
            $site->status === PageStatus::Blocked => new Unread(Unread::BLOCKED, $site->details()),
            $young && ($site->status === PageStatus::MovedOffSite || ! $site->readable()) => $unsure('young_no_site'),
            $site->status === PageStatus::MovedOffSite => $this->archive($company, self::SITE_MOVED, $site->details()),
            ! $site->readable() => $this->archive($company, self::NO_SITE, $site->details()),
            default => $this->decide($company, $result, $young),
        }, $site->answered()];
    }

    /**
     * A site that was read: verify the lead's own unverified address it publishes, else record its best new address,
     * or archive the lead when it shows none.
     */
    private function decide(Company $company, FinderResult $result, bool $young): string
    {
        if ($result->emails === []) {
            $thin = $result->site->status === PageStatus::Thin;
            if ($thin && $young) {
                return $this->skipped($company, 'young_no_site');
            }
            $details = $result->site->details() + ['pages' => $this->pageUrls($result->site)];

            return $this->archive($company, $thin ? self::NO_SITE : self::NO_EMAIL, $details);
        }
        $published = $this->publishedOwnAddress($company, $result->emails);
        if ($published !== null) {
            [$contact, $email] = $published;

            return $this->verify($company, $contact, self::VERIFIED_PUBLISHED, ['source_url' => mb_substr($email->pageUrl, 0, self::AUDIT_TEXT)])
                ? self::EMAIL : self::SKIPPED;
        }
        $email = $this->firstUnknown($result->emails);
        if ($email === null) {
            // Every address shown is already a contact (bounced here, another lead's, or not verified): a person decides.
            return $this->skipped($company, 'email_known');
        }

        return $this->record($company, $email) ? self::EMAIL : self::SKIPPED;
    }

    /**
     * Rule own_domain_mx: an unverified address of the lead on the company's own domain whose domain has an MX record.
     */
    private function ownDomainAddress(Company $company): ?Contact
    {
        if (! (bool) config('outreach.tidy.verify_own_domain', true)) {
            return null;
        }

        foreach ($this->unverifiedOwnAddresses($company) as $contact) {
            if ($this->mail->hasMx(self::hostOf((string) $contact->email))) {
                return $contact;
            }
        }

        return null;
    }

    /**
     * Rule published_on_own_site: the first address the site shows that is an unverified address of this lead.
     *
     * @param  array<int, SiteEmail>  $emails
     * @return array{0: Contact, 1: SiteEmail}|null
     */
    private function publishedOwnAddress(Company $company, array $emails): ?array
    {
        $own = $this->unverifiedOwnAddresses($company)->keyBy(fn (Contact $c): string => strtolower((string) $c->email));
        foreach ($emails as $email) {
            if ($own->has(strtolower($email->email))) {
                return [$own->get(strtolower($email->email)), $email];
            }
        }

        return null;
    }

    /**
     * Active contacts of the lead with an unknown (or unset) email status whose address is on the company's own domain
     * or a subdomain of it, never a free-mail one.
     *
     * @return Collection<int, Contact>
     */
    private function unverifiedOwnAddresses(Company $company): Collection
    {
        $domain = preg_replace('/^www\./', '', strtolower(trim((string) $company->domain)));
        if ($domain === '' || in_array($domain, self::FREE_MAIL, true)) {
            return collect();
        }

        return Contact::query()->where('company_id', $company->id)
            ->where('do_not_contact', false)->whereNull('unsubscribed_at')
            ->where(fn (Builder $q) => $q->whereNull('email_status')->orWhere('email_status', 'unknown'))
            ->whereNotNull('email')->where('email', '!=', '')
            ->orderBy('created_at')->orderBy('id')->get()
            ->filter(function (Contact $c) use ($domain): bool {
                $host = self::hostOf((string) $c->email);

                return ! in_array($host, self::FREE_MAIL, true) && ($host === $domain || str_ends_with($host, '.'.$domain));
            })->values();
    }

    private static function hostOf(string $email): string
    {
        return strtolower(substr((string) strrchr($email, '@'), 1));
    }

    /**
     * Verify the lead's own address, if the lead is still eligible and the contact still unverified and active.
     *
     * @param  array<string, mixed>  $details  for the audit
     */
    private function verify(Company $company, Contact $contact, string $reason, array $details = []): bool
    {
        try {
            $verified = DB::connection('advisor')->transaction(function () use ($company, $contact, $reason, $details): bool {
                if ($this->lockEligible($company) === null) {
                    return false;
                }
                $locked = Contact::query()->where('company_id', $company->id)->lockForUpdate()->find($contact->id);
                if ($locked === null || $locked->do_not_contact || $locked->unsubscribed_at !== null
                    || ! in_array($locked->email_status, [null, 'unknown'], true)) {
                    return false;
                }
                $this->contacts->upsert(Actor::system(), ['company_id' => $company->id, 'contact_id' => $locked->id, 'email_status' => 'verified']);
                $this->audit->log(Actor::system(), 'contact.verified', 'contact', $locked->id, [
                    'company_id' => $company->id, 'email' => $locked->email, 'reason' => $reason,
                ] + $details);

                return true;
            });
        } catch (RuleViolation $e) {
            $this->skipped($company, $e->reason);

            return false;
        }
        if (! $verified) {
            $this->skipped($company, 'changed');
        }

        return $verified;
    }

    /** @param  array<int, SiteEmail>  $emails */
    private function firstUnknown(array $emails): ?SiteEmail
    {
        $known = Contact::query()->whereIn('email', array_map(static fn (SiteEmail $e): string => $e->email, $emails))
            ->pluck('email')->flip();
        foreach ($emails as $email) {
            if (! isset($known[$email->email])) {
                return $email;
            }
        }

        return null;
    }

    private function record(Company $company, SiteEmail $email): bool
    {
        try {
            $recorded = DB::connection('advisor')->transaction(function () use ($company, $email): bool {
                if ($this->lockEligible($company) === null) {
                    return false;
                }
                $contact = $this->contacts->upsert(Actor::system(), [
                    'company_id' => $company->id,
                    'full_name' => $email->teamName(),
                    'role_type' => $email->roleType,
                    'email' => $email->email,
                    'email_status' => 'verified', // published by the company itself and its domain takes mail
                    'language' => null,
                ])['contact'];
                $this->audit->log(Actor::system(), 'contact.found_on_site', 'contact', $contact->id, [
                    'company_id' => $company->id, 'email' => $email->email,
                    'source_url' => mb_substr($email->pageUrl, 0, self::AUDIT_TEXT),
                ]);

                return true;
            });
        } catch (RuleViolation $e) {
            // contact_limit (two active unverified contacts) or duplicate (another lead took it meanwhile).
            $this->skipped($company, $e->reason);

            return false;
        }
        if (! $recorded) {
            $this->skipped($company, 'changed');
        }

        return $recorded;
    }

    /**
     * Archive a lead that is still eligible under the lock.
     *
     * @param  array<string, mixed>  $details  the precise cause, for company.tidy_archived
     * @return string the reason, or SKIPPED when the lead changed during the run
     */
    private function archive(Company $company, string $reason, array $details): string
    {
        try {
            return DB::connection('advisor')->transaction(function () use ($company, $reason, $details): string {
                $locked = $this->lockEligible($company);
                if ($locked === null) {
                    return $this->skipped($company, 'changed');
                }
                $this->archiveLocked($locked, $reason, $details);

                return $reason;
            });
        } catch (RuleViolation $e) {
            // A verified contact committed while we waited for the lock: StageMachine refuses, the lead stays.
            return $this->skipped($company, $e->reason);
        }
    }

    /** @param  array<string, mixed>  $details */
    private function archiveLocked(Company $locked, string $reason, array $details): void
    {
        $this->stages->apply(Actor::system(), $locked, Stage::CLOSED_NO_CONTACT, $reason);
        $this->audit->log(Actor::system(), self::ARCHIVED_AUDIT, 'company', $locked->id, ['reason' => $reason] + $details);
    }

    /** UnreadStreak's writer: never throws, so one failed write cannot stop the run. */
    private function writeUnread(Company $company, Unread $unread): string
    {
        try {
            return $this->night($company, $unread);
        } catch (Throwable $e) {
            report($e);

            return self::FAILED;
        }
    }

    /**
     * One night the site could not be looked at; the UNREAD_NIGHTS-th since the lead's last stage change archives it.
     *
     * @return string the waiting outcome (Unread::waiting()), an archive reason (SITE_UNREACHABLE, SITE_BLOCKED, NO_DNS)
     *                or SKIPPED
     */
    private function night(Company $company, Unread $unread): string
    {
        try {
            return DB::connection('advisor')->transaction(function () use ($company, $unread): string {
                $locked = $this->lockEligible($company);
                if ($locked === null) {
                    return $this->skipped($company, 'changed');
                }
                $this->audit->log(Actor::system(), self::UNREAD_AUDIT, 'company', $locked->id, [
                    'night' => Carbon::now()->setTimezone(self::TIMEZONE)->toDateString(), 'cause' => $unread->kind,
                ] + $unread->details);
                $nights = $this->unreadNights($locked);
                if ($nights < self::UNREAD_NIGHTS) {
                    return $unread->waiting();
                }
                $reason = match ($unread->kind) {
                    Unread::BLOCKED => self::SITE_BLOCKED,
                    Unread::NO_DNS => self::NO_DNS,
                    default => self::SITE_UNREACHABLE, // unreachable, or a non-public address
                };
                $this->archiveLocked($locked, $reason, ['nights' => $nights] + $unread->details);

                return $reason;
            });
        } catch (RuleViolation $e) {
            return $this->skipped($company, $e->reason);
        }
    }

    /** Separate nights the lead's site could not be looked at since its last stage change (the audit is append-only). */
    private function unreadNights(Company $company): int
    {
        return (int) AuditEntry::query()
            ->where('entity', 'company')->where('entity_id', $company->id)->where('action', self::UNREAD_AUDIT)
            ->when($company->stage_changed_at !== null, fn (Builder $q) => $q->where('created_at', '>=', $company->fromDateTime($company->stage_changed_at)))
            ->selectRaw("count(distinct payload_json->>'night') as nights")
            ->value('nights');
    }

    /** @return array<int, string> the URLs read, cut for the audit */
    private function pageUrls(SiteRead $site): array
    {
        return array_map(static fn (array $page): string => mb_substr($page['url'], 0, self::AUDIT_TEXT), $site->pages);
    }

    /** The lead, locked, if it is still one the tidy may change (a person or the pipeline may have moved it). */
    private function lockEligible(Company $company): ?Company
    {
        return $this->eligible(Carbon::now(), $this->ignoreAge)->whereKey($company->id)->lockForUpdate()->first();
    }

    /** Younger than MIN_AGE_DAYS: only possible in a `--now` run. */
    private function isYoung(Company $company): bool
    {
        return $this->ignoreAge && ! self::oldEnough(Company::query()->whereKey($company->id), Carbon::now())->exists();
    }

    private function skipped(Company $company, string $reason): string
    {
        Log::info('outreach.tidy.skipped', ['company' => $company->id, 'reason' => $reason]);

        return self::SKIPPED;
    }
}
