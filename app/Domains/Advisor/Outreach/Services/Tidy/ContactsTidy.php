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
use App\Domains\Advisor\Outreach\Services\Pipeline\SiteUnreachable;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The nightly tidy of «Топилди» (owner decision 2026-09-30, command outreach:contacts-tidy): a lead in «Топилди» for
 * at least MIN_AGE_DAYS that still has no active contact with a verified email gets one from its own website, or is
 * archived as closed_no_contact. A lead once reopened from closed_no_contact is never archived by the tidy again.
 *
 *  - An address found (ContactFinder) is recorded as a "<Mailbox> team" contact with a verified email; the lead stays
 *    found and the pipeline's verify step takes it on. The page it came from is in the audit (contact.found_on_site).
 *  - No usable site, or no address the CRM may record: archived with reason no_site / no_email_on_site.
 *  - A site unreachable at the network level is not decided on the first night: the attempt is audited
 *    (company.tidy_unreachable, one per night) and the lead is archived with reason site_unreachable only on its
 *    UNREACHABLE_NIGHTS-th night. Nights before the lead's last stage change do not count.
 *  - UnreachableStreak guards against our own outage: 5 unreachable in a row and a silent canary stop the run.
 *  - A lead whose address cannot be recorded (the CRM knows every address shown, two active unverified contacts
 *    fill it, another lead has the address) or that changed during the run is skipped; a person decides.
 *  - One lead's unexpected error is reported and the run goes on.
 * Every write is the system's, through ContactService and StageMachine, audited. Nothing is drafted, approved or sent.
 */
final class ContactsTidy
{
    public const MIN_AGE_DAYS = 3;

    public const UNREACHABLE_NIGHTS = 3;

    /** Nights are counted in the zone the command is scheduled in. */
    public const TIMEZONE = 'Asia/Tashkent';

    /** Archive reason of a site unreachable on UNREACHABLE_NIGHTS nights. */
    public const SITE_UNREACHABLE = 'site_unreachable';

    /** Outcomes of one lead besides the archive reasons (TidySummary::ARCHIVE_REASONS). */
    public const EMAIL = 'email';

    public const UNREACHABLE = 'unreachable';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    private const UNREACHABLE_AUDIT = 'company.tidy_unreachable';

    public function __construct(
        private readonly ContactFinder $finder,
        private readonly ContactService $contacts,
        private readonly StageMachine $stages,
        private readonly AuditLogger $audit,
        private readonly Canary $canary,
    ) {}

    /**
     * «Топилди» leads in that stage for MIN_AGE_DAYS, without an active contact that has a verified, non-empty
     * email, and never moved out of closed_no_contact before (a reopen is a decision the tidy does not undo).
     *
     * The age is counted from stage_changed_at, or from created_at for rows without one. Each column is compared
     * on its own, never coalesced: created_at is a naive UTC timestamp and stage_changed_at a timestamptz, and a
     * coalesce would read created_at in the session zone (Asia/Tashkent), 5 hours early.
     *
     * @return Builder<Company>
     */
    public function eligible(Carbon $now): Builder
    {
        $cutoff = (new Company)->fromDateTime($now->copy()->subDays(self::MIN_AGE_DAYS));

        return Company::query()
            ->where('stage', Stage::FOUND)
            ->where(fn (Builder $q) => $q->where('stage_changed_at', '<=', $cutoff)
                ->orWhere(fn (Builder $q) => $q->whereNull('stage_changed_at')->where('created_at', '<=', $cutoff)))
            ->whereDoesntHave('contacts', fn (Builder $c) => $c->active()->withVerifiedEmail())
            ->whereNotExists(fn ($audit) => $audit->from('outreach_audit_log as reopened')
                ->where('reopened.entity', 'company')
                ->whereRaw('reopened.entity_id = outreach_companies.id::text')
                ->where('reopened.action', 'company.stage_changed')
                ->whereRaw("reopened.payload_json->>'from' = ?", [Stage::CLOSED_NO_CONTACT])
                ->whereRaw("reopened.payload_json->>'to' = ?", [Stage::FOUND]));
    }

    /**
     * @param  int  $batch  at most this many leads, best ICP score first; the rest wait for the next night
     * @param  Carbon  $until  no lead is started after this moment
     */
    public function run(int $batch, Carbon $until): TidySummary
    {
        $counts = array_fill_keys([self::EMAIL, ...TidySummary::ARCHIVE_REASONS, self::UNREACHABLE, self::SKIPPED, self::FAILED], 0);
        $streak = new UnreachableStreak($this->recordUnreachable(...), $this->canary->answers(...));
        $stopped = null;
        $leads = $this->eligible(Carbon::now())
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
            if ($streak->tripped()) {
                $stopped = TidySummary::STOPPED_NETWORK;
                Log::warning('outreach.tidy.network_down', [
                    'note' => UnreachableStreak::LIMIT.' sites in a row were unreachable and the canary did not answer: no more leads touched',
                ]);

                break;
            }
        }
        foreach ($streak->settle() as $outcome) {
            $counts[$outcome]++; // no trip: the held leads were the leads' own
        }

        return new TidySummary(
            $counts[self::EMAIL],
            array_intersect_key($counts, array_flip(TidySummary::ARCHIVE_REASONS)),
            $counts[self::UNREACHABLE],
            $counts[self::SKIPPED],
            $counts[self::FAILED],
            $stopped,
        );
    }

    /** @return array<int, string> the outcomes of this lead and of the held leads its site read settled */
    private function tidyOne(Company $company, UnreachableStreak $streak): array
    {
        try {
            $outcome = $this->tidy($company);
        } catch (SiteUnreachable $e) {
            return $streak->failed($company, $e->getMessage());
        } catch (Throwable $e) {
            report($e); // one bad lead (a bug, a DB error) must not stop the run

            return [self::FAILED];
        }

        return [$outcome, ...$streak->settle()]; // a site answered: the network works
    }

    /**
     * @return string EMAIL | NO_EMAIL | NO_SITE | SKIPPED
     *
     * @throws SiteUnreachable nothing is written
     */
    private function tidy(Company $company): string
    {
        $result = $this->finder->find((string) $company->domain);
        if ($result->site->status === PageStatus::NoDns) {
            throw new SiteUnreachable('dns: '.$company->domain.' does not resolve'); // decided like before, for now
        }
        $missing = ! $result->site->readable() ? FinderResult::NO_SITE : ($result->emails === [] ? FinderResult::NO_EMAIL : null);
        if ($missing !== null) {
            return $this->archive($company, $missing) ? $missing : self::SKIPPED;
        }
        $email = $this->firstUnknown($result->emails);
        if ($email === null) {
            // Every address shown is already a contact (bounced here, another lead's, or not verified): a person decides.
            return $this->skipped($company, 'email_known');
        }

        return $this->record($company, $email) ? self::EMAIL : self::SKIPPED;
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
                    'company_id' => $company->id, 'email' => $email->email, 'source_url' => $email->pageUrl,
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

    /** Archive a lead that is still eligible under the lock; false (skipped) when it changed during the run. */
    private function archive(Company $company, string $reason): bool
    {
        $archived = DB::connection('advisor')->transaction(function () use ($company, $reason): bool {
            $locked = $this->lockEligible($company);
            if ($locked === null) {
                return false;
            }
            $this->stages->apply(Actor::system(), $locked, Stage::CLOSED_NO_CONTACT, $reason);

            return true;
        });
        if (! $archived) {
            $this->skipped($company, 'changed');
        }

        return $archived;
    }

    /** UnreachableStreak's recorder: never throws, so one failed write cannot stop the run. */
    private function recordUnreachable(Company $company, string $error): string
    {
        try {
            return $this->unreachable($company, $error);
        } catch (Throwable $e) {
            report($e);

            return self::FAILED;
        }
    }

    /** @return string UNREACHABLE (waits for another night) | SITE_UNREACHABLE (archived) | SKIPPED */
    private function unreachable(Company $company, string $error): string
    {
        return DB::connection('advisor')->transaction(function () use ($company, $error): string {
            $locked = $this->lockEligible($company);
            if ($locked === null) {
                return $this->skipped($company, 'changed');
            }
            $this->audit->log(Actor::system(), self::UNREACHABLE_AUDIT, 'company', $locked->id, [
                'night' => Carbon::now()->setTimezone(self::TIMEZONE)->toDateString(),
                'error' => mb_substr($error, 0, 200),
            ]);
            if ($this->unreachableNights($locked) < self::UNREACHABLE_NIGHTS) {
                return self::UNREACHABLE;
            }
            $this->stages->apply(Actor::system(), $locked, Stage::CLOSED_NO_CONTACT, self::SITE_UNREACHABLE);

            return self::SITE_UNREACHABLE;
        });
    }

    /** Separate nights the lead's site was unreachable since its last stage change (the audit is append-only). */
    private function unreachableNights(Company $company): int
    {
        return (int) AuditEntry::query()
            ->where('entity', 'company')->where('entity_id', $company->id)->where('action', self::UNREACHABLE_AUDIT)
            ->when($company->stage_changed_at !== null, fn (Builder $q) => $q->where('created_at', '>=', $company->fromDateTime($company->stage_changed_at)))
            ->selectRaw("count(distinct payload_json->>'night') as nights")
            ->value('nights');
    }

    /** The lead, locked, if it is still one the tidy may change (a person or the pipeline may have moved it). */
    private function lockEligible(Company $company): ?Company
    {
        return $this->eligible(Carbon::now())->whereKey($company->id)->lockForUpdate()->first();
    }

    private function skipped(Company $company, string $reason): string
    {
        Log::info('outreach.tidy.skipped', ['company' => $company->id, 'reason' => $reason]);

        return self::SKIPPED;
    }
}
