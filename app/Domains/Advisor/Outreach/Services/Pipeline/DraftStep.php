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
use Illuminate\Support\Carbon;

/**
 * ④ Drafts the 3-step series from the approved templates plus one checked AI
 * sentence (spec 2026-09-29 §4, §6). Drafts only: approval stays with a person.
 *
 * Outcomes per lead: drafted (AI sentence), fallback (no-facts sentence),
 * retry (bad sentence, try again next run), parked (a person must look),
 * unapproved (language not approved yet; waits without an attempt).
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
    ) {}

    /**
     * @return array{drafted: int, fallback: int, retry: int, parked: int, unapproved: int, limit: int}
     *
     * @throws AiNodeUnavailable
     */
    public function run(int $batch, Carbon $now): array
    {
        $counts = ['drafted' => 0, 'fallback' => 0, 'retry' => 0, 'parked' => 0, 'unapproved' => 0, 'limit' => 0];
        $leads = $this->queries->toDraft()->with('country')
            ->orderByRaw('icp_score desc nulls last')->orderBy('created_at')->orderBy('id')
            ->limit($batch)->get();

        foreach ($leads as $company) {
            if ($this->limitReached()) {
                $counts['limit']++;
                break;
            }
            $counts[$this->draft($company)]++;
        }

        return $counts;
    }

    private function draft(Company $company): string
    {
        $contact = $this->contact($company);
        if ($contact === null) {
            return 'retry';
        }
        $language = $this->language($company);
        if (! LetterTemplates::isApproved($language)) {
            return 'unapproved';
        }

        $name = LetterTemplates::clean((string) $company->name);
        $industry = LetterTemplates::industryKey($company->industry);
        $facts = is_array($company->facts) ? $company->facts : [];
        $maxAttempts = (int) config('outreach.pipeline.max_hook_attempts', 3);
        $hook = null;
        $source = 'fallback';

        if (($facts['status'] ?? null) === 'ok' && (int) $company->pipeline_attempts < $maxAttempts) {
            try {
                $out = $this->node->hook($name, $language, $facts, $company->region_city);
            } catch (AiNodeRejected $e) {
                // The node refused this one request; count it as a failed attempt, the run goes on.
                $out = ['ok' => false, 'sentence' => '', 'problems' => ['node_rejected: '.mb_substr($e->getMessage(), 0, 120)]];
            }
            $factsText = implode(' ', array_filter([
                (string) ($facts['what_they_do'] ?? ''), ...array_map('strval', (array) ($facts['facts'] ?? [])), (string) $company->region_city,
            ]));
            $problems = $out['ok']
                ? HookRules::problems($out['sentence'], $language, $name, $factsText)
                : ($out['problems'] !== [] ? $out['problems'] : ['node_rejected']);

            if ($problems === []) {
                $hook = $out['sentence'];
                $source = 'ai';
            } else {
                $attempts = (int) $company->pipeline_attempts + 1;
                $company->forceFill([
                    'pipeline_attempts' => $attempts,
                    'pipeline_error' => mb_substr('hook: '.implode(', ', $problems), 0, 300),
                ])->save();
                if ($attempts < $maxAttempts) {
                    return 'retry';
                }
            }
        }
        $hook ??= LetterTemplates::fallbackHook($language, $name, $industry);

        $letters = LetterTemplates::series($language, new LetterVars($name, LetterTemplates::personName($contact->full_name, $name), $industry, $hook));
        $problems = DraftGuard::problems($language, $letters, $name);
        if ($problems !== []) {
            return $this->park($company, 'draft_guard: '.implode(', ', $problems));
        }

        try {
            $this->series->create(Actor::system(), ['contact_id' => $contact->id, 'language' => $language, 'steps' => $letters], 'local_ai');
        } catch (RuleViolation $e) {
            return $this->park($company, 'series: '.$e->getMessage());
        }

        $company->forceFill(['pipeline_attempts' => 0, 'pipeline_error' => null])->save();
        $this->audit->log(Actor::system(), 'pipeline.drafted', 'company', $company->id, [
            'language' => $language, 'hook' => $source, 'contact_id' => $contact->id,
        ]);

        return $source === 'ai' ? 'drafted' : 'fallback';
    }

    private function contact(Company $company): ?Contact
    {
        $order = "array['".implode("','", self::ROLE_ORDER)."']::text[]";

        return Contact::query()->active()
            ->where('company_id', $company->id)
            ->where('email_status', 'verified')
            ->whereNotNull('email')
            ->orderByRaw("array_position({$order}, role_type) nulls last")
            ->orderBy('created_at')->orderBy('id')
            ->first();
    }

    /** The country's language when a template exists for it, otherwise English (spec §6.1). */
    private function language(Company $company): string
    {
        $lang = (string) ($company->country?->default_language ?: 'en');

        return LetterTemplates::has($lang) ? $lang : 'en';
    }

    private function limitReached(): bool
    {
        $limit = (int) config('outreach.pipeline.draft_limit', 0);

        return $limit > 0 && Message::query()->where('drafted_by', 'local_ai')->where('sequence_step', 1)->count() >= $limit;
    }

    private function park(Company $company, string $reason): string
    {
        $company->forceFill(['pipeline_parked_at' => now(), 'pipeline_error' => mb_substr($reason, 0, 300)])->save();
        $this->audit->log(Actor::system(), 'pipeline.parked', 'company', $company->id, ['reason' => $reason]);

        return 'parked';
    }
}
