<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Pipeline\SanctionsStep;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The automatic sanctions screening on the Sending page's pipeline panel: the data's date and freshness, today's
 * automatic results and the leads with a possible match that wait for a person (company card → sanctions control).
 */
final class SanctionsStatus
{
    private const POSSIBLE_LIST = 50;

    /** Candidates named per lead in the panel list (the card shows all). */
    private const PANEL_CANDIDATES = 2;

    public function __construct(private readonly SanctionsDataset $dataset) {}

    /**
     * @return array{enabled: bool, dataset_updated_at: ?string, stale: bool, refresh_error: ?string,
     *     possible: list<array{company_id: string, name: string, matched: ?string, at: ?string}>, possible_total: int}
     */
    public function summary(Carbon $now): array
    {
        $state = $this->dataset->state();
        $updatedAt = is_string($state['updated_at'] ?? null) ? $state['updated_at'] : null;
        $last = is_array($state['last_refresh'] ?? null) ? $state['last_refresh'] : [];
        $waiting = $this->waiting();

        return [
            'enabled' => (bool) config('outreach.sanctions.enabled'),
            'dataset_updated_at' => $updatedAt,
            'max_age_days' => SanctionsDataset::maxAgeDays(),
            // missing or older than max_age_days: the pipeline screens nothing
            'stale' => ! ($this->dataset->hasIndex() && $this->dataset->isFresh($updatedAt, $now)),
            'refresh_error' => ($last['outcome'] ?? null) === 'failed' ? (string) ($last['detail'] ?? '') : null,
            'possible' => (clone $waiting)->orderByDesc('p.created_at')->limit(self::POSSIBLE_LIST)
                ->get(['p.entity_id', 'p.payload_json', 'p.created_at', 'c.name'])
                ->map(function (object $row): array {
                    $payload = json_decode((string) $row->payload_json, true);
                    $candidates = self::candidates(is_array($payload) ? $payload : []);

                    return [
                        'company_id' => (string) $row->entity_id,
                        'name' => (string) $row->name,
                        'matched' => $candidates[0]['name'] ?? null,
                        // the first PANEL_CANDIDATES, and how many there are
                        'candidates' => array_map(static fn (array $c): array => ['entity_id' => $c['entity_id'], 'name' => $c['name']], array_slice($candidates, 0, self::PANEL_CANDIDATES)),
                        'candidates_total' => is_int($payload['candidates_total'] ?? null) ? $payload['candidates_total'] : count($candidates),
                        'at' => $row->created_at !== null ? Carbon::parse($row->created_at)->toIso8601String() : null,
                    ];
                })->all(),
            // the list above stops at POSSIBLE_LIST; this is how many there are
            'possible_total' => (clone $waiting)->count(),
        ];
    }

    /**
     * Automatic results of the Tashkent day: leads the system marked clear, leads it left for a person.
     *
     * @return array{clear: int, possible: int}
     */
    public function today(Carbon $now): array
    {
        $midnight = $now->copy()->setTimezone('Asia/Tashkent')->startOfDay()->toIso8601String();
        $today = fn () => AuditEntry::query()->where('entity', 'company')->where('created_at', '>=', $midnight);

        return [
            'clear' => $today()->where('action', 'company.sanctions_checked')->where('actor', 'system')
                ->whereRaw("payload_json->>'to' = 'clear'")->count(),
            'possible' => $today()->where('action', SanctionsStep::POSSIBLE_MATCH)->distinct()->count('entity_id'),
        ];
    }

    /**
     * The candidates of the lead's latest possible match that named any (a `held` record of a later version names
     * none), for a person to decide in the company card; null when there is none or the lead is no longer unchecked.
     *
     * @return array{at: ?string, dataset_updated_at: ?string, candidates: list<array<string, mixed>>, candidates_total: int}|null
     */
    public function forCompany(Company $company): ?array
    {
        if ($company->sanctions_status !== 'unchecked') {
            return null;
        }
        $entry = self::withCandidates(AuditEntry::query()->where('entity', 'company')->where('entity_id', $company->id))
            ->where('action', SanctionsStep::POSSIBLE_MATCH)->orderByDesc('created_at')->first();
        if ($entry === null) {
            return null;
        }
        $payload = is_array($entry->payload_json) ? $entry->payload_json : [];
        $candidates = self::candidates($payload);

        return [
            'at' => $entry->created_at?->toIso8601String(),
            'dataset_updated_at' => is_string($payload['dataset_updated_at'] ?? null) ? $payload['dataset_updated_at'] : null,
            'candidates' => array_map(static fn (array $c): array => $c + ['url' => self::entityUrl($c['entity_id'])], $candidates),
            'candidates_total' => is_int($payload['candidates_total'] ?? null) ? $payload['candidates_total'] : count($candidates),
        ];
    }

    /** The entity's public page on OpenSanctions. */
    public static function entityUrl(string $entityId): string
    {
        return 'https://www.opensanctions.org/entities/'.rawurlencode($entityId).'/';
    }

    /**
     * @param  array<string, mixed>  $payload  a possible-match audit payload
     * @return list<array{entity_id: string, name: string, matched_name: ?string, datasets: list<string>, countries: list<string>, rule: ?string}>
     */
    private static function candidates(array $payload): array
    {
        $out = [];
        foreach (is_array($payload['candidates'] ?? null) ? $payload['candidates'] : [] as $c) {
            if (is_array($c) && is_string($c['entity_id'] ?? null) && is_string($c['name'] ?? null)) {
                $out[] = [
                    'entity_id' => $c['entity_id'], 'name' => $c['name'],
                    'matched_name' => is_string($c['matched_name'] ?? null) ? $c['matched_name'] : null,
                    'datasets' => array_values(array_filter((array) ($c['datasets'] ?? []), 'is_string')),
                    'countries' => array_values(array_filter((array) ($c['countries'] ?? []), 'is_string')),
                    'rule' => is_string($c['rule'] ?? null) ? $c['rule'] : null,
                ];
            }
        }

        return $out;
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Builder<AuditEntry>|Builder
     *
     * @param  T  $query
     * @return T
     */
    private static function withCandidates($query)
    {
        return $query->whereRaw("jsonb_array_length(coalesce(payload_json->'candidates', '[]'::jsonb)) > 0");
    }

    /** Leads still `unchecked` with their latest possible match that named a candidate. */
    private function waiting(): Builder
    {
        $latest = self::withCandidates(AuditEntry::query()->toBase())
            ->selectRaw('distinct on (entity_id) entity_id, payload_json, created_at')
            ->where('entity', 'company')->where('action', SanctionsStep::POSSIBLE_MATCH)
            ->orderBy('entity_id')->orderByDesc('created_at');

        return DB::connection('advisor')->query()->fromSub($latest, 'p')
            ->join('outreach_companies as c', fn ($join) => $join->whereRaw('c.id::text = p.entity_id'))
            ->where('c.sanctions_status', 'unchecked');
    }
}
