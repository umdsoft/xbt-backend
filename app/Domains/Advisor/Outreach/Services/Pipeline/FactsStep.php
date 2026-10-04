<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsReopener;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ② Company facts: the server reads the website, the AI-node extracts facts.
 * A lead without a usable site gets status `no_site` (its letter uses the
 * no-facts sentence); that is not an error. A lead the node refuses gets
 * status `thin` plus a pipeline_error, so the refusal stays visible. A site
 * that cannot be reached at the network level stores nothing: the lead is
 * read again on a later run. FailureStreak holds such leads, and leads that
 * threw, until it is clear whether the cause was theirs (counted) or common
 * to all (3 in a row and the canary site does not answer, or 3 errors in a
 * row: the step stops, nothing counted). facts.domain is the domain read, so
 * a corrected domain is read again (PipelineQueries::toFacts).
 * facts.brand_name is the name the company uses on its own site (the CRM
 * may hold a registry-style legal name), kept only for `ok` facts and only
 * when BrandName anchors it to this lead; DraftStep addresses the letter to it.
 *
 * A lead parked because its site stayed unreachable (LeadFailures::MAX_ERRORS network failures, over several runs)
 * is given up on at the start of the next run (owner decision 2026-10-04): it gets `no_site` facts, recording the
 * failure, and goes on to the sanctions screening and a letter with the no-facts sentence instead of waiting.
 */
final class FactsStep
{
    public function __construct(
        private readonly PipelineQueries $queries,
        private readonly WebsiteReader $reader,
        private readonly AiNodeClient $node,
        private readonly AuditLogger $audit,
        private readonly PipelineHealth $health,
        private readonly LeadFailures $failures,
        private readonly Canary $canary,
        private readonly SanctionsReopener $sanctionsReopener,
    ) {}

    /** The parked lead's reason, as LeadFailures writes it for FailureStreak::sites. */
    public const UNREACHABLE_REASON = 'facts: site_unreachable:%';

    /**
     * @param  NodeOutageCheck|null  $outages  one per pipeline run, shared with the draft step
     * @return array{ok: int, thin: int, no_site: int, unreachable: int, failed: int, parked: int}
     *
     * @throws AiNodeUnavailable the node is down: nothing is written on any lead
     */
    public function run(int $batch, Carbon $now, ?NodeOutageCheck $outages = null): array
    {
        $outages ??= new NodeOutageCheck($this->node);
        $counts = ['ok' => 0, 'thin' => 0, 'no_site' => 0, 'unreachable' => 0, 'failed' => 0, 'parked' => 0];
        $rejections = new RejectionStreak($this->health);
        $sites = FailureStreak::sites($this->failures, $this->health, fn (): bool => $this->canary->answers());
        $errors = FailureStreak::errors($this->failures, $this->health, 'facts');
        $counts['no_site'] += $this->giveUpUnreachable($now);
        $leads = $this->queries->inTurn($this->queries->toFacts())->limit($batch)->get();

        try {
            foreach ($leads as $company) {
                if ($sites->tripped() || $errors->tripped()) {
                    break; // a common cause (no network, a bug): the rest waits for a later run
                }
                $settlesErrors = true;
                try {
                    $outcome = $this->extract($company, $now, $rejections);
                } catch (SiteUnreachable $e) {
                    // The network or the site may be down for a while: no facts are stored, the lead is read again later.
                    $counts['parked'] += $sites->failed($company, 'site_unreachable: '.$e->getMessage());
                    $outcome = 'unreachable';
                } catch (AiNodeUnavailable $e) {
                    if (! $outages->isLeadFailure($e)) {
                        throw $e; // the node is down: no lead is touched
                    }
                    $outcome = $this->failures->failed($company, 'facts', 'node: '.$e->getMessage()) ? 'parked' : 'failed';
                    $settlesErrors = false;
                } catch (Throwable $e) {
                    // One bad lead (a DB error, an unforeseen client error) must not stop the run for every lead.
                    report($e);
                    $errors->failed($company, 'error: '.LeadFailures::describe($e));
                    [$outcome, $settlesErrors] = ['failed', false];
                }
                $counts[$outcome]++;
                // Outside the lead's try: a DB error while counting other leads is never taken for this lead's error.
                if (in_array($outcome, ['ok', 'thin', 'no_site'], true)) {
                    $counts['parked'] += $sites->settle(); // a site answered: the network works
                }
                if ($settlesErrors) {
                    $counts['parked'] += $errors->settle(); // this lead did not throw
                }
            }
        } finally {
            // No trip: the held failures were the leads' own (settle() never throws).
            $counts['parked'] += $sites->settle() + $errors->settle();
        }

        return $counts;
    }

    /**
     * Verified leads parked for an unreachable site and still without facts: `no_site` facts with the failure, the
     * park lifted. Each under its row lock; a lead a person meanwhile retried or changed is left alone.
     *
     * @return int leads given up on
     */
    public function giveUpUnreachable(Carbon $now): int
    {
        $ids = Company::query()->where('stage', Stage::VERIFIED)->whereNull('facts')->whereNotNull('pipeline_parked_at')
            ->where('pipeline_error', 'like', self::UNREACHABLE_REASON)->orderBy('id')->pluck('id');

        $given = 0;
        foreach ($ids as $id) {
            $given += DB::connection('advisor')->transaction(function () use ($id, $now): int {
                $company = Company::query()->whereKey($id)->lockForUpdate()->first();
                if ($company === null || $company->stage !== Stage::VERIFIED || $company->facts !== null
                    || $company->pipeline_parked_at === null || ! str_starts_with((string) $company->pipeline_error, 'facts: site_unreachable:')) {
                    return 0;
                }
                $reason = (string) $company->pipeline_error;
                $company->forceFill([
                    'facts' => [
                        'what_they_do' => '', 'facts' => [], 'brand_name' => '', 'source_url' => null,
                        'domain' => (string) $company->domain, 'fetched_at' => $now->toIso8601String(), 'model' => null,
                        'status' => 'no_site', 'unreachable' => mb_substr($reason, 0, 300),
                    ],
                    'pipeline_parked_at' => null, 'pipeline_errors' => 0, 'pipeline_error' => null, 'pipeline_tried_at' => null,
                ])->save();
                $this->audit->log(Actor::system(), 'company.facts_extracted', 'company', $company->id, [
                    'status' => 'no_site', 'source_url' => null, 'rejected' => false, 'brand_name' => '', 'unreachable' => $reason,
                ]);

                return 1;
            });
        }

        return $given;
    }

    /**
     * @return string the facts status written: ok | thin | no_site
     *
     * @throws SiteUnreachable nothing is written
     */
    private function extract(Company $company, Carbon $now, RejectionStreak $streak): string
    {
        $page = $this->reader->read((string) $company->domain);
        $facts = [
            'what_they_do' => '', 'facts' => [], 'brand_name' => '', 'source_url' => $page['url'] ?? null,
            'domain' => (string) $company->domain, 'fetched_at' => $now->toIso8601String(), 'model' => null, 'status' => 'no_site',
        ];
        $error = null;

        if ($page !== null) {
            try {
                $out = $this->node->facts((string) $company->name, (string) $company->domain, $page['text']);
                $streak->answered();
                $status = $out['enough'] && $out['what_they_do'] !== '' ? 'ok' : 'thin';
                $facts = array_merge($facts, [
                    'what_they_do' => mb_substr($out['what_they_do'], 0, 300),
                    'facts' => array_slice(array_map(static fn (string $f): string => mb_substr($f, 0, 160), $out['facts']), 0, 3),
                    'brand_name' => $status === 'ok'
                        ? BrandName::fromSite($out['brand_name'], $page['text'], (string) $company->name, (string) $company->domain)
                        : '',
                    'model' => $out['model'] !== '' ? $out['model'] : null,
                    'status' => $status,
                ]);
            } catch (AiNodeRejected $e) {
                // The node refused this one request: the lead gets the no-facts sentence, the refusal a trace.
                $streak->rejected();
                $error = 'facts: node_rejected: '.mb_substr($e->getMessage(), 0, 120);
                $facts['status'] = 'thin';
                Log::warning('outreach.pipeline.facts_rejected', ['company' => $company->id, 'error' => $e->getMessage()]);
            }
        }

        DB::connection('advisor')->transaction(function () use ($company, $facts, $error): void {
            // The step is done with this lead: a failure trace from earlier runs goes (a refusal keeps its own).
            $company->forceFill([
                'facts' => $facts, 'pipeline_errors' => 0, 'pipeline_error' => $error, 'pipeline_tried_at' => null,
            ])->save();
            // brand_name is the one automatic decision that renames the letter: keep it answerable from the log.
            $this->audit->log(Actor::system(), 'company.facts_extracted', 'company', $company->id, [
                'status' => $facts['status'], 'source_url' => $facts['source_url'], 'rejected' => $error !== null,
                'brand_name' => $facts['brand_name'],
            ]);
            // A system sanctions clear held only for the names it compared: a new brand name is screened again.
            $this->sanctionsReopener->recheck(Actor::system(), $company);
        });

        return $facts['status'];
    }
}
