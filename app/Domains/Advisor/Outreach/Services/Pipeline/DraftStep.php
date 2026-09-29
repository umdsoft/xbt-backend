<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Letters\DraftGuard;
use App\Domains\Advisor\Outreach\Services\Letters\HookRules;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Letters\LetterVars;
use App\Domains\Advisor\Outreach\Services\SeriesService;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ④ Drafts the 3-step series from the approved templates plus one checked AI
 * sentence (spec 2026-09-29 §4, §6). Drafts only: approval stays with a person.
 *
 * A company gets at most one series. The slow node call runs without a lock;
 * the series is then written under the company's row lock after the lead is
 * checked again, so a series someone wrote meanwhile is never doubled.
 *
 * Outcomes per lead: drafted (AI sentence), fallback (no-facts sentence),
 * retry (bad sentence, try again next run), parked (a person must look),
 * unapproved (the language lost its approval during the run; such leads are not selected),
 * skipped (the lead changed under us; the next run decides again),
 * limit (left undrafted because the shadow limit was reached),
 * failed (an error on this lead; recorded, the run goes on; parked at the attempts limit).
 */
final class DraftStep
{
    /** Who receives the letter when a lead has two active contacts. */
    private const ROLE_ORDER = ['ceo', 'cto', 'coo', 'founder', 'vp_engineering', 'head_of_delivery', 'bd', 'hr', 'other'];

    public function __construct(
        private readonly PipelineQueries $queries,
        private readonly AiNodeClient $node,
        private readonly SeriesService $series,
        private readonly AuditLogger $audit,
        private readonly PipelineHealth $health,
        private readonly LeadFailures $failures,
    ) {}

    /**
     * @param  NodeOutageCheck|null  $outages  one per pipeline run, shared with the facts step
     * @return array{drafted: int, fallback: int, retry: int, parked: int, unapproved: int, skipped: int, limit: int, failed: int}
     *
     * @throws AiNodeUnavailable the node is down: nothing is written on any lead
     */
    public function run(int $batch, Carbon $now, ?NodeOutageCheck $outages = null): array
    {
        $outages ??= new NodeOutageCheck($this->node);
        $counts = ['drafted' => 0, 'fallback' => 0, 'retry' => 0, 'parked' => 0, 'unapproved' => 0, 'skipped' => 0, 'limit' => 0, 'failed' => 0];
        $streak = new RejectionStreak($this->health);
        $errors = FailureStreak::errors($this->failures, $this->health, 'draft');
        $leads = $this->queries->inTurn($this->queries->toDraft())->with('country')->limit($batch)->get()->values();

        try {
            foreach ($leads as $i => $company) {
                if ($errors->tripped()) {
                    break; // a common cause (a bug): the rest waits for a later run
                }
                if ($this->limitReached()) {
                    $counts['limit'] = $leads->count() - $i;
                    break;
                }
                try {
                    $outcome = $this->draft($company, $streak);
                    $counts['parked'] += $errors->settle(); // this lead did not throw
                    $counts[$outcome]++;
                } catch (AiNodeUnavailable $e) {
                    if (! $outages->isLeadFailure($e)) {
                        throw $e; // the node is down: no lead is touched
                    }
                    $counts[$this->failures->failed($company, 'draft', 'node: '.$e->getMessage()) ? 'parked' : 'failed']++;
                } catch (Throwable $e) {
                    // One bad lead (a DB error, an unforeseen client error) must not stop the run for every lead.
                    report($e);
                    $errors->failed($company, 'error: '.LeadFailures::describe($e));
                    $counts['failed']++;
                }
            }
        } finally {
            $counts['parked'] += self::settle($errors); // no trip: the held failures were the leads' own
        }

        return $counts;
    }

    /** Counting is a side record when the run is already stopping: a failure to count is reported, not thrown. */
    private static function settle(FailureStreak $errors): int
    {
        try {
            return $errors->settle();
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    private function draft(Company $company, RejectionStreak $streak): string
    {
        $name = self::letterName($company);
        if ($name === '') {
            return $this->park($company, 'company_empty');
        }
        if ($this->contact($company) === null) {
            return 'skipped'; // the contact went away after the lead was selected
        }
        // toDraft() already selects approved languages only; this catches an approval withdrawn during the run.
        $language = $this->queries->letterLanguage($company);
        if (! LetterTemplates::isApproved($language)) {
            return 'unapproved';
        }

        $hook = null;
        if ($this->asksNode($company)) {
            [$hook, $problems] = $this->nodeHook($company, $name, $language, $streak);
            if ($hook === null && $this->recordRejectedHook($company, $problems) < $this->maxAttempts()) {
                return 'retry';
            }
        }
        $source = $hook !== null ? 'ai' : 'fallback';
        $hook ??= LetterTemplates::fallbackHook($language, $name, LetterTemplates::industryKey($company->industry));

        return $this->write($company, $name, $language, $hook, $source);
    }

    /**
     * The name the whole letter uses (hook request and checks, subject, greeting, body, guard): the brand the
     * company's own site shows (FactsStep verified it against the site text and anchored it to this lead), else
     * the CRM name, which may be a registry-style legal name. The anchor is checked again here, so facts stored
     * before that rule cannot name the letter after a partner or a slogan. The CRM name itself is never changed.
     */
    private static function letterName(Company $company): string
    {
        $facts = is_array($company->facts) ? $company->facts : [];
        $brand = LetterTemplates::clean(is_string($facts['brand_name'] ?? null) ? $facts['brand_name'] : '');
        $crm = LetterTemplates::clean((string) $company->name);
        $usable = $brand !== '' && ($facts['status'] ?? null) === 'ok'
            && BrandName::usable($brand, $crm, (string) $company->domain);

        return $usable ? $brand : $crm;
    }

    /** The contact's person name; also null when the contact is named with the company's CRM name (a mailbox). */
    private static function person(Contact $contact, string $letterName, string $crmName): ?string
    {
        $person = LetterTemplates::personName($contact->full_name, $letterName);

        return $person !== null && LetterTemplates::personName($contact->full_name, $crmName) !== null ? $person : null;
    }

    /** The node is asked while the lead has usable facts and hook attempts left. */
    private function asksNode(Company $company): bool
    {
        $facts = is_array($company->facts) ? $company->facts : [];

        return ($facts['status'] ?? null) === 'ok' && (int) $company->pipeline_attempts < $this->maxAttempts();
    }

    /**
     * The node's sentence, checked again by our own rules (never trust the node). The CRM city is neither sent
     * nor a fact: native reviewers found it turned into invented "headquarters in <city>" claims.
     *
     * @return array{0: ?string, 1: array<int, string>} [the accepted sentence or null, problems]
     *
     * @throws AiNodeUnavailable also on the LIMIT-th refusal in a row
     */
    private function nodeHook(Company $company, string $name, string $language, RejectionStreak $streak): array
    {
        $facts = is_array($company->facts) ? $company->facts : [];
        try {
            $out = $this->node->hook($name, $language, $facts, null);
            $streak->answered();
        } catch (AiNodeRejected $e) {
            // The node refused this one request: a failed attempt for this lead, the run goes on.
            $streak->rejected();

            return [null, ['node_rejected: '.mb_substr($e->getMessage(), 0, 120)]];
        }
        if (! $out['ok']) {
            return [null, $out['problems'] !== [] ? $out['problems'] : ['node_rejected']];
        }

        // The letter name opens the sentence, so its digits ("Code51", "37signals") are known numbers too.
        $factsText = implode(' ', array_filter([
            $name, (string) ($facts['what_they_do'] ?? ''), ...array_map('strval', (array) ($facts['facts'] ?? [])),
        ]));
        $problems = HookRules::problems($out['sentence'], $language, $name, $factsText);

        return [$problems === [] ? $out['sentence'] : null, $problems];
    }

    /**
     * @param  array<int, string>  $problems
     * @return int the attempts now used
     */
    private function recordRejectedHook(Company $company, array $problems): int
    {
        $attempts = (int) $company->pipeline_attempts + 1;
        DB::connection('advisor')->transaction(function () use ($company, $problems, $attempts): void {
            $company->forceFill([
                'pipeline_attempts' => $attempts,
                'pipeline_error' => mb_substr('hook: '.implode(', ', $problems), 0, 300),
                'pipeline_tried_at' => now(), // behind the other leads on the next run
            ])->save();
            $this->audit->log(Actor::system(), 'pipeline.hook_rejected', 'company', $company->id, [
                'problems' => $problems, 'attempts' => $attempts,
            ]);
        });

        return $attempts;
    }

    /** Compose and store the series under the company's row lock, if the lead still qualifies. */
    private function write(Company $company, string $name, string $language, string $hook, string $source): string
    {
        try {
            return DB::connection('advisor')->transaction(function () use ($company, $name, $language, $hook, $source): string {
                $locked = Company::query()->whereKey($company->id)->lockForUpdate()->first();
                if ($locked === null || ! $this->queries->toDraft()->whereKey($company->id)->exists()) {
                    return 'skipped'; // someone wrote, parked or changed the lead during the node call
                }
                $contact = $this->contact($locked);
                if ($contact === null) {
                    return 'skipped';
                }

                $person = self::person($contact, $name, (string) $locked->name);
                $letters = LetterTemplates::series($language, new LetterVars($name, $person, LetterTemplates::industryKey($locked->industry), $hook));
                $problems = DraftGuard::problems($language, $letters, $name);
                if ($problems !== []) {
                    return $this->park($locked, 'draft_guard: '.implode(', ', $problems));
                }

                $this->series->create(Actor::system(), ['contact_id' => $contact->id, 'language' => $language, 'steps' => $letters], 'local_ai');
                $locked->forceFill([
                    'pipeline_attempts' => 0, 'pipeline_errors' => 0, 'pipeline_error' => null, 'pipeline_tried_at' => null,
                ])->save();
                $this->audit->log(Actor::system(), 'pipeline.drafted', 'company', $locked->id, [
                    'language' => $language, 'hook' => $source, 'contact_id' => $contact->id,
                ]);

                return $source === 'ai' ? 'drafted' : 'fallback';
            });
        } catch (RuleViolation $e) {
            // The transaction is rolled back; a lost race is not a reason to bother a person.
            if ($e->reason === RuleViolation::ALREADY_OPEN || $this->stageOf($company) !== Stage::VERIFIED) {
                return 'skipped';
            }

            return $this->park($company, 'series: '.$e->getMessage());
        }
    }

    /**
     * The best active verified contact by role. A contact whose email or email domain is suppressed (the list
     * SeriesService::assertDraftable checks) is skipped while another one is left. When all are suppressed the
     * best one is still returned, so SeriesService refuses it and the lead is parked for a person instead of
     * being picked again every run.
     */
    private function contact(Company $company): ?Contact
    {
        $order = "array['".implode("','", self::ROLE_ORDER)."']::text[]";
        $suppressed = "exists (select 1 from outreach_suppressions s where s.email = lower(outreach_contacts.email)
            or s.domain = substring(lower(outreach_contacts.email) from '@([^@]*)$'))";

        return Contact::query()->active()
            ->where('company_id', $company->id)
            ->where('email_status', 'verified')
            ->whereNotNull('email')
            ->orderByRaw($suppressed) // false (not suppressed) sorts first
            ->orderByRaw("array_position({$order}, role_type) nulls last")
            ->orderBy('created_at')->orderBy('id')
            ->first();
    }

    private function maxAttempts(): int
    {
        return (int) config('outreach.pipeline.max_hook_attempts', 3);
    }

    private function stageOf(Company $company): ?string
    {
        $stage = Company::query()->whereKey($company->id)->value('stage');

        return $stage === null ? null : (string) $stage;
    }

    private function limitReached(): bool
    {
        $limit = (int) config('outreach.pipeline.draft_limit', 30);

        return $limit > 0 && Message::query()->where('drafted_by', 'local_ai')->where('sequence_step', 1)->count() >= $limit;
    }

    private function park(Company $company, string $reason): string
    {
        DB::connection('advisor')->transaction(function () use ($company, $reason): void {
            $company->forceFill(['pipeline_parked_at' => now(), 'pipeline_error' => mb_substr($reason, 0, 300)])->save();
            $this->audit->log(Actor::system(), 'pipeline.parked', 'company', $company->id, ['reason' => $reason]);
        });

        return 'parked';
    }
}
