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
 * read again on a later run (an attempt), and UnreachableStreak stops the
 * step when the server itself cannot reach sites. facts.domain is the domain
 * read, so a corrected domain is read again (PipelineQueries::toFacts).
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
     * @return array{ok: int, thin: int, no_site: int, unreachable: int, failed: int, parked: int}
     *
     * @throws AiNodeUnavailable nothing is saved for the lead being processed (it only goes behind the others)
     */
    public function run(int $batch, Carbon $now): array
    {
        $counts = ['ok' => 0, 'thin' => 0, 'no_site' => 0, 'unreachable' => 0, 'failed' => 0, 'parked' => 0];
        $rejections = new RejectionStreak($this->health);
        $sites = new UnreachableStreak($this->health);
        $leads = $this->queries->inTurn($this->queries->toFacts())->limit($batch)->get();

        foreach ($leads as $company) {
            if ($sites->stopped()) {
                break; // the server cannot reach sites now: the rest waits for a later run
            }
            try {
                $counts[$this->extract($company, $now, $rejections, $sites)]++;
            } catch (AiNodeUnavailable $e) {
                $this->recordOutage($company, $e);
                throw $e;
            } catch (Throwable $e) {
                // One bad lead (a DB error, an unforeseen client error) must not stop the run for every lead.
                report($e);
                $counts[$this->failures->failed($company, 'facts', 'error: '.LeadFailures::describe($e)) ? 'parked' : 'failed']++;
            }
        }

        return $counts;
    }

    /** @return string the facts status written (ok | thin | no_site), or unreachable | parked when nothing was */
    private function extract(Company $company, Carbon $now, RejectionStreak $streak, UnreachableStreak $sites): string
    {
        try {
            $page = $this->reader->read((string) $company->domain);
        } catch (SiteUnreachable $e) {
            // The network or the site may be down for a while: no facts are stored, the lead is read again later.
            $sites->failed($e->getMessage());

            return $this->failures->failed($company, 'facts', 'site_unreachable: '.$e->getMessage()) ? 'parked' : 'unreachable';
        }
        $sites->reached();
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
                'facts' => $facts, 'pipeline_attempts' => 0, 'pipeline_error' => $error, 'pipeline_tried_at' => null,
            ])->save();
            // brand_name is the one automatic decision that renames the letter: keep it answerable from the log.
            $this->audit->log(Actor::system(), 'company.facts_extracted', 'company', $company->id, [
                'status' => $facts['status'], 'source_url' => $facts['source_url'], 'rejected' => $error !== null,
                'brand_name' => $facts['brand_name'],
            ]);
        });

        return $facts['status'];
    }

    /** The outage is what stops the run: failing to note it on the lead must not hide it. */
    private function recordOutage(Company $company, AiNodeUnavailable $e): void
    {
        try {
            $this->failures->outage($company, 'facts', $e->getMessage());
        } catch (Throwable $noted) {
            report($noted);
        }
    }
}
