<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;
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
 * to all (3 in a row: the step stops, nothing counted). facts.domain is the
 * domain read, so a corrected domain is read again (PipelineQueries::toFacts).
 * facts.brand_name is the name the company uses on its own site (the CRM
 * may hold a registry-style legal name), kept only for `ok` facts and only
 * when BrandName anchors it to this lead; DraftStep addresses the letter to it.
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
    ) {}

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
        $sites = FailureStreak::sites($this->failures, $this->health);
        $errors = FailureStreak::errors($this->failures, $this->health, 'facts');
        $leads = $this->queries->inTurn($this->queries->toFacts())->limit($batch)->get();

        try {
            foreach ($leads as $company) {
                if ($sites->tripped() || $errors->tripped()) {
                    break; // a common cause (no network, a bug): the rest waits for a later run
                }
                try {
                    $outcome = $this->extract($company, $now, $rejections, $sites);
                    if ($outcome !== 'unreachable') {
                        $counts['parked'] += $sites->settle(); // a site answered: the network works
                    }
                    $counts['parked'] += $errors->settle(); // this lead did not throw
                    $counts[$outcome]++;
                } catch (AiNodeUnavailable $e) {
                    if (! $outages->isLeadFailure($e)) {
                        throw $e; // the node is down: no lead is touched
                    }
                    $counts[$this->failures->failed($company, 'facts', 'node: '.$e->getMessage()) ? 'parked' : 'failed']++;
                } catch (Throwable $e) {
                    // One bad lead (a DB error, an unforeseen client error) must not stop the run for every lead.
                    report($e);
                    $errors->failed($company, 'error: '.LeadFailures::describe($e));
                    $counts['failed']++;
                }
            }
        } finally {
            $counts['parked'] += self::settle($sites, $errors); // no trip: the held failures were the leads' own
        }

        return $counts;
    }

    /** Counting is a side record when the run is already stopping: a failure to count is reported, not thrown. */
    private static function settle(FailureStreak ...$streaks): int
    {
        $parked = 0;
        foreach ($streaks as $streak) {
            try {
                $parked += $streak->settle();
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $parked;
    }

    /** @return string the facts status written (ok | thin | no_site), or unreachable when nothing was */
    private function extract(Company $company, Carbon $now, RejectionStreak $streak, FailureStreak $sites): string
    {
        try {
            $page = $this->reader->read((string) $company->domain);
        } catch (SiteUnreachable $e) {
            // The network or the site may be down for a while: no facts are stored, the lead is read again later.
            $sites->failed($company, 'site_unreachable: '.$e->getMessage());

            return 'unreachable';
        }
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
        });

        return $facts['status'];
    }
}
