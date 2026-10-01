<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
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
            // missing or older than max_age_days: the pipeline screens nothing
            'stale' => ! ($this->dataset->hasIndex() && $this->dataset->isFresh($updatedAt, $now)),
            'refresh_error' => ($last['outcome'] ?? null) === 'failed' ? (string) ($last['detail'] ?? '') : null,
            'possible' => (clone $waiting)->orderByDesc('p.created_at')->limit(self::POSSIBLE_LIST)
                ->get(['p.entity_id', 'p.payload_json', 'p.created_at', 'c.name'])
                ->map(function (object $row): array {
                    $payload = json_decode((string) $row->payload_json, true);
                    $first = is_array($payload) ? ($payload['candidates'][0] ?? null) : null;

                    return [
                        'company_id' => (string) $row->entity_id,
                        'name' => (string) $row->name,
                        'matched' => is_array($first) && is_string($first['name'] ?? null) ? $first['name'] : null,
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

    /** Leads still `unchecked` with their latest possible match. */
    private function waiting(): Builder
    {
        $latest = AuditEntry::query()->toBase()
            ->selectRaw('distinct on (entity_id) entity_id, payload_json, created_at')
            ->where('entity', 'company')->where('action', SanctionsStep::POSSIBLE_MATCH)
            ->orderBy('entity_id')->orderByDesc('created_at');

        return DB::connection('advisor')->query()->fromSub($latest, 'p')
            ->join('outreach_companies as c', fn ($join) => $join->whereRaw('c.id::text = p.entity_id'))
            ->where('c.sanctions_status', 'unchecked');
    }
}
