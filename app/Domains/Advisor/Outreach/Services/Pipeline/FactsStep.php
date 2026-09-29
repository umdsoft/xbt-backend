<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Support\Carbon;

/**
 * ② Company facts: the server reads the website, the AI-node extracts facts.
 * A lead without a usable site gets status `no_site` (its letter uses the
 * no-facts sentence); that is not an error.
 */
final class FactsStep
{
    public function __construct(
        private readonly PipelineQueries $queries,
        private readonly WebsiteReader $reader,
        private readonly AiNodeClient $node,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{ok: int, thin: int, no_site: int}
     *
     * @throws AiNodeUnavailable nothing is saved for the lead being processed
     */
    public function run(int $batch, Carbon $now): array
    {
        $counts = ['ok' => 0, 'thin' => 0, 'no_site' => 0];
        $leads = $this->queries->toFacts()
            ->orderByRaw('icp_score desc nulls last')->orderBy('created_at')->orderBy('id')
            ->limit($batch)->get();

        foreach ($leads as $company) {
            $page = $this->reader->read((string) $company->domain);
            $facts = [
                'what_they_do' => '', 'facts' => [], 'source_url' => $page['url'] ?? null,
                'fetched_at' => $now->toIso8601String(), 'model' => null, 'status' => 'no_site',
            ];
            if ($page !== null) {
                try {
                    $out = $this->node->facts((string) $company->name, (string) $company->domain, $page['text']);
                } catch (AiNodeRejected) {
                    // The node refused this one request (e.g. validation); the lead is drafted with the no-facts sentence.
                    $out = ['what_they_do' => '', 'facts' => [], 'enough' => false, 'model' => ''];
                }
                $facts = array_merge($facts, [
                    'what_they_do' => mb_substr($out['what_they_do'], 0, 300),
                    'facts' => array_slice(array_map(static fn (string $f): string => mb_substr($f, 0, 160), $out['facts']), 0, 3),
                    'model' => $out['model'] !== '' ? $out['model'] : null,
                    'status' => $out['enough'] && $out['what_they_do'] !== '' ? 'ok' : 'thin',
                ]);
            }

            $company->forceFill(['facts' => $facts])->save();
            $this->audit->log(Actor::system(), 'company.facts_extracted', 'company', $company->id, [
                'status' => $facts['status'], 'source_url' => $facts['source_url'],
            ]);
            $counts[$facts['status']]++;
        }

        return $counts;
    }
}
