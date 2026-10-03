<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsStatus;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** The pipeline panel on the Sending page (spec 2026-09-29 §7). */
final class PipelineStatus
{
    private const PARKED_LIST = 50;

    public function __construct(
        private readonly PipelineQueries $queries,
        private readonly PipelineHealth $health,
        private readonly AuditLogger $audit,
        private readonly SanctionsStatus $sanctions,
        private readonly PipelineRequest $request,
    ) {}

    /** @return array<string, mixed> */
    public function summary(Carbon $now): array
    {
        // created_at holds UTC without a zone: compare with the Tashkent midnight in UTC.
        $todayUtc = $now->copy()->setTimezone('Asia/Tashkent')->startOfDay()->utc()->format('Y-m-d H:i:s');
        $local = fn () => Message::query()->where('drafted_by', 'local_ai')->where('sequence_step', 1);

        return [
            'enabled' => (bool) config('outreach.pipeline.enabled'),
            'node' => $this->health->get(),
            'run' => $this->run($now, (bool) config('outreach.pipeline.enabled')),
            // Without a valid canary (a bare hostname) dead domains cannot be told from an outage (FactsStep).
            'canary_invalid' => ! WebsiteReader::isDomain(strtolower(trim((string) config('outreach.pipeline.canary_domain')))),
            'queue' => [
                'to_verify' => $this->queries->toVerify()->count(),
                'to_facts' => $this->queries->toFacts()->count(),
                'waiting_sanctions' => $this->queries->waitingSanctions()->count(),
                'waiting_template' => $this->queries->waitingTemplate()->count(),
                'to_draft' => $this->queries->toDraft()->count(),
            ],
            'facts_today' => $this->factsToday($now),
            'drafted_today' => $local()->where('created_at', '>=', $todayUtc)->count(),
            'drafted_total' => $local()->count(),
            'draft_limit' => (int) config('outreach.pipeline.draft_limit', 30),
            // «Хат тайёрлаш» (Kanban «Текширилди»): the request being worked on, and the one that closed last
            'request' => ['open' => $this->request->current(), 'last' => $this->request->last()],
            'templates' => [
                'available' => LetterTemplates::LANGUAGES,
                'approved' => LetterTemplates::approvedLanguages(),
                // letter language => draftable leads waiting for that language's approval
                'waiting' => (object) $this->queries->waitingTemplateByLanguage(),
            ],
            'parked' => $this->queries->parked()->orderByDesc('pipeline_parked_at')->limit(self::PARKED_LIST)
                ->get(['id', 'name', 'pipeline_error', 'pipeline_parked_at'])
                ->map(fn (Company $c): array => [
                    'company_id' => $c->id,
                    'name' => $c->name,
                    'error' => $c->pipeline_error,
                    'parked_at' => $c->pipeline_parked_at?->toIso8601String(),
                ])->all(),
            // the list above stops at PARKED_LIST; this is how many there are
            'parked_total' => $this->queries->parked()->count(),
            // automatic sanctions screening: data date, possible matches waiting for a person (SanctionsStep)
            'sanctions' => $this->sanctions->summary($now),
            'sanctions_today' => $this->sanctions->today($now),
        ];
    }

    /**
     * "Қайта уриниш": the lead goes back into the queue. Facts that found no usable site (no_site, thin) are
     * cleared too, so the site is read again: they may come from a transient failure or a wrong domain.
     *
     * @return array{company_id: string, name: string}
     */
    public function retry(Actor $actor, string $companyId): array
    {
        $company = Str::isUuid($companyId) ? Company::query()->find($companyId) : null;
        if ($company === null) {
            throw new RuleViolation(RuleViolation::NOT_FOUND, 'Лид топилмади.');
        }

        $status = is_array($company->facts) ? ($company->facts['status'] ?? null) : null;
        $reread = in_array($status, ['no_site', 'thin'], true);
        $company->forceFill([
            'pipeline_parked_at' => null, 'pipeline_attempts' => 0, 'pipeline_errors' => 0, 'pipeline_error' => null,
            'pipeline_tried_at' => null,
        ] + ($reread ? ['facts' => null] : []))->save();
        $this->audit->log($actor, 'pipeline.retry', 'company', $company->id, $reread ? ['facts_cleared' => $status] : []);

        return ['company_id' => $company->id, 'name' => (string) $company->name];
    }

    /**
     * The last run. stuck, while the pipeline is on: a run started over STUCK_AFTER_SECONDS ago without finishing
     * (it died), or the last finished run is older than that (nothing runs any more): the pipeline may stand still.
     *
     * @return array{started_at: ?string, finished_at: ?string, outcome: ?string, sites_unreachable: ?string, systemic_error: ?string, skipped_at: ?string, stuck: bool}|null
     */
    private function run(Carbon $now, bool $enabled): ?array
    {
        $run = $this->health->run();
        if ($run === null) {
            return null;
        }
        $at = static fn (string $key): ?Carbon => is_string($run[$key] ?? null) ? Carbon::parse($run[$key]) : null;
        // A started run that never finished died after STUCK_AFTER_SECONDS; a quiet pipeline is stuck only after
        // its own interval plus that margin (owner decision 2026-10-01: a run every 2 hours).
        $finished = $at('finished_at');
        $started = $at('started_at');
        $diedBefore = $now->copy()->subSeconds(PipelineHealth::STUCK_AFTER_SECONDS);
        $quietBefore = $now->copy()->subSeconds(PipelineSchedule::minutes() * 60 + PipelineHealth::STUCK_AFTER_SECONDS);
        $died = $started !== null && ($finished === null || $finished->lt($started)) && $started->lt($diedBefore);
        $quiet = ($finished ?? $started) !== null && ($finished ?? $started)->lt($quietBefore);

        return [
            'started_at' => $run['started_at'] ?? null,
            'finished_at' => $run['finished_at'] ?? null,
            'outcome' => $run['outcome'] ?? null,
            'sites_unreachable' => $run['sites_unreachable'] ?? null,
            'systemic_error' => $run['systemic_error'] ?? null,
            'skipped_at' => $run['skipped_at'] ?? null,
            'stuck' => $enabled && ($died || $quiet),
        ];
    }

    /**
     * Site reads of the Tashkent day by outcome (facts.fetched_at, stored with its offset). no_site and thin
     * leads get the generic sentence, so a jump here shows a site-reading problem.
     *
     * @return array{ok: int, thin: int, no_site: int}
     */
    private function factsToday(Carbon $now): array
    {
        $midnight = $now->copy()->setTimezone('Asia/Tashkent')->startOfDay()->toIso8601String();
        // Guarded cast: a value that is not an ISO timestamp never breaks the panel.
        $fetchedAt = "case when facts->>'fetched_at' ~ '^\\d{4}-\\d{2}-\\d{2}T' then (facts->>'fetched_at')::timestamptz end";
        $reads = Company::query()->whereNotNull('facts')->whereRaw("{$fetchedAt} >= ?::timestamptz", [$midnight])
            ->toBase()->selectRaw("facts->>'status' as outcome, count(*) as reads")->groupBy('outcome')
            ->pluck('reads', 'outcome');

        return ['ok' => (int) ($reads['ok'] ?? 0), 'thin' => (int) ($reads['thin'] ?? 0), 'no_site' => (int) ($reads['no_site'] ?? 0)];
    }
}
