<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Letters\HookRules;
use App\Domains\Advisor\Outreach\Support\Actor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ② Company facts: the server reads the website, the AI-node extracts facts.
 * A lead without a usable site gets status `no_site` (its letter uses the
 * no-facts sentence); that is not an error. A lead the node refuses gets
 * status `thin` plus a pipeline_error, so the refusal stays visible.
 * facts.brand_name is the name the company uses on its own site (the CRM
 * may hold a registry-style legal name); DraftStep addresses the letter to it.
 */
final class FactsStep
{
    /** Length bounds (characters) of a stored brand name. */
    private const BRAND_MIN = 2;

    private const BRAND_MAX = 80;

    public function __construct(
        private readonly PipelineQueries $queries,
        private readonly WebsiteReader $reader,
        private readonly AiNodeClient $node,
        private readonly AuditLogger $audit,
        private readonly PipelineHealth $health,
    ) {}

    /**
     * @return array{ok: int, thin: int, no_site: int}
     *
     * @throws AiNodeUnavailable nothing is saved for the lead being processed
     */
    public function run(int $batch, Carbon $now): array
    {
        $counts = ['ok' => 0, 'thin' => 0, 'no_site' => 0];
        $streak = new RejectionStreak($this->health);
        $leads = $this->queries->toFacts()
            ->orderByRaw('icp_score desc nulls last')->orderBy('created_at')->orderBy('id')
            ->limit($batch)->get();

        foreach ($leads as $company) {
            $counts[$this->extract($company, $now, $streak)]++;
        }

        return $counts;
    }

    /** @return string the facts status written: ok | thin | no_site */
    private function extract(Company $company, Carbon $now, RejectionStreak $streak): string
    {
        $page = $this->reader->read((string) $company->domain);
        $facts = [
            'what_they_do' => '', 'facts' => [], 'brand_name' => '', 'source_url' => $page['url'] ?? null,
            'fetched_at' => $now->toIso8601String(), 'model' => null, 'status' => 'no_site',
        ];
        $error = null;

        if ($page !== null) {
            try {
                $out = $this->node->facts((string) $company->name, (string) $company->domain, $page['text']);
                $streak->answered();
                $facts = array_merge($facts, [
                    'what_they_do' => mb_substr($out['what_they_do'], 0, 300),
                    'facts' => array_slice(array_map(static fn (string $f): string => mb_substr($f, 0, 160), $out['facts']), 0, 3),
                    'brand_name' => self::brandName($out['brand_name'], $page['text']),
                    'model' => $out['model'] !== '' ? $out['model'] : null,
                    'status' => $out['enough'] && $out['what_they_do'] !== '' ? 'ok' : 'thin',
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
            $company->forceFill(['facts' => $facts] + ($error !== null ? ['pipeline_error' => $error] : []))->save();
            $this->audit->log(Actor::system(), 'company.facts_extracted', 'company', $company->id, [
                'status' => $facts['status'], 'source_url' => $facts['source_url'], 'rejected' => $error !== null,
            ]);
        });

        return $facts['status'];
    }

    /**
     * The node's brand name, kept only when it is 2..80 characters, carries no contact details and the website
     * text we sent shows it (case-insensitively): the node is never trusted to have copied it rather than made it up.
     */
    private static function brandName(string $brand, string $siteText): string
    {
        $brand = trim(preg_replace('/\s+/u', ' ', $brand) ?? '');
        $length = mb_strlen($brand);
        if ($length < self::BRAND_MIN || $length > self::BRAND_MAX || HookRules::hasContactDetails($brand)) {
            return '';
        }
        $site = preg_replace('/\s+/u', ' ', $siteText) ?? '';

        return mb_stripos($site, $brand) !== false ? $brand : '';
    }
}
