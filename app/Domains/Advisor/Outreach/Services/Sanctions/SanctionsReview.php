<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\SanctionsService;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\BlockedCountries;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Bulk review of the automatic screening's possible matches (owner decision 2026-10-02): a person clears the obvious
 * false ones in one go (GET/POST /sanctions/review). The rules of the sanctions check stay:
 * - only an actor allowed to mark sanctions sees or clears anything (SanctionsService::authorize), and clearing is a
 *   person's act in the web UI: no other channel (there is no MCP tool for it either);
 * - each lead is cleared by SanctionsService::mark as that person, audited (company.sanctions_checked) with
 *   bulk_review, the possible-match record the person saw (reviewed_record) and its candidate ids;
 * - only a lead that is `unchecked` with a possible-match record naming candidates, outside the blocked countries,
 *   is cleared; any other id is skipped, so an unscreened lead is never cleared here (review I2);
 * - the clear acts on what the person saw (compliance fix round): each item names the record its row showed, and
 *   when the lead's latest record naming candidates is another one (a newer screening, or another lead's record),
 *   the lead is skipped as `changed` and the page shows the new record after its reload;
 * - `hit` is never set here: it stays a per-company decision in the company card.
 */
final class SanctionsReview
{
    /** Leads per clear request. */
    public const BULK_MAX = 200;

    public const PER_PAGE = 100;

    public const PER_PAGE_MAX = 200;

    public const CLEARED = 'cleared';

    public const SKIPPED = 'skipped';

    public const ERROR = 'error';

    /** A newer screening named candidates since the list was loaded. */
    public const CHANGED = 'changed';

    public const CHANGED_MESSAGE = 'Текширув янгиланган — қайта кўриб чиқинг';

    /** Candidate names written into the decision's source. */
    private const SOURCE_NAMES = 3;

    public function __construct(
        private readonly SanctionsService $sanctions,
        private readonly SanctionsStatus $status,
    ) {}

    /** @throws RuleViolation forbidden: the actor may not mark sanctions */
    public function authorize(Actor $actor): void
    {
        $this->sanctions->authorize($actor);
    }

    /** @return array{rows: list<array<string, mixed>>, total: int} */
    public function page(Actor $actor, int $page, int $perPage): array
    {
        $this->authorize($actor);

        return $this->status->review(max(1, $page), max(1, min(self::PER_PAGE_MAX, $perPage)));
    }

    /**
     * Clears each lead on its own: one lead's refusal or failure never stops the others.
     *
     * @param  list<array{company_id: string, record_id: string}>  $items  each lead with the possible-match record its row showed
     * @return array{results: list<array{company_id: string, name: ?string, result: string, reason: ?string, message: ?string}>,
     *     totals: array{cleared: int, skipped: int, error: int}}
     */
    public function clear(Actor $actor, array $items): array
    {
        $this->authorize($actor);
        if ($actor->via !== Stage::VIA_UI || $actor->user === null) {
            throw new RuleViolation(RuleViolation::FORBIDDEN, 'Оммавий «Тоза» белгисини фақат инсон веб-интерфейс орқали қўяди.');
        }
        $seen = [];
        foreach ($items as $item) {
            $seen[(string) $item['company_id']] ??= (string) $item['record_id']; // a lead once: its first item counts
        }
        if ($seen === [] || count($seen) > self::BULK_MAX) {
            throw new RuleViolation(RuleViolation::INVALID_INPUT, 'Бир сўровда 1 тадан '.self::BULK_MAX.' тагача компания.', ['max' => self::BULK_MAX]);
        }

        $results = [];
        foreach ($seen as $id => $recordId) {
            $results[] = $this->clearOne($actor, (string) $id, $recordId);
        }
        $count = fn (string $result): int => count(array_filter($results, static fn (array $r): bool => $r['result'] === $result));

        return [
            'results' => $results,
            'totals' => ['cleared' => $count(self::CLEARED), 'skipped' => $count(self::SKIPPED), 'error' => $count(self::ERROR)],
        ];
    }

    /** @return array{company_id: string, name: ?string, result: string, reason: ?string, message: ?string} */
    private function clearOne(Actor $actor, string $id, string $recordId): array
    {
        $name = null;
        try {
            [$result, $reason, $message] = DB::connection('advisor')->transaction(function () use ($actor, $id, $recordId, &$name): array {
                // The screening writes its possible-match records under this lock too (SanctionsStep): read after it.
                $company = Str::isUuid($id) ? Company::query()->whereKey($id)->lockForUpdate()->first() : null;
                if ($company === null) {
                    return [self::SKIPPED, 'not_found', 'Лид топилмади.'];
                }
                $name = (string) $company->name;
                $record = $this->status->latestRecord($company);
                $skip = match (true) {
                    $company->sanctions_status !== 'unchecked' => ['not_unchecked', 'Санкция ҳолати «Текширилмаган» эмас — бу ерда ўзгартирилмайди.'],
                    BlockedCountries::blocks($company->country_code) => [BlockedCountries::REASON, BlockedCountries::refusal($company->country_code)],
                    $record === null => ['not_flagged', 'Автоматик текширув бу лидда шубҳали мослик қайд этмаган — бу ерда «Тоза» деб белгиланмайди.'],
                    strtolower((string) $record->id) !== strtolower($recordId) => [self::CHANGED, self::CHANGED_MESSAGE],
                    default => null,
                };
                if ($skip !== null) {
                    return [self::SKIPPED, ...$skip];
                }
                // The record the person saw (its id matched): its candidates are what was reviewed.
                $possible = SanctionsStatus::present($record);
                $this->sanctions->mark($actor, $company->id, 'clear', self::source($possible), [
                    'bulk_review' => true,
                    'reviewed_record' => $possible['record_id'],
                    'reviewed_candidates' => array_values(array_column($possible['candidates'], 'entity_id')),
                ]);

                return [self::CLEARED, null, null];
            });
        } catch (RuleViolation $e) {
            [$result, $reason, $message] = [self::ERROR, $e->reason, $e->getMessage()];
        } catch (Throwable $e) {
            report($e); // one lead's unexpected failure must not stop the others
            [$result, $reason, $message] = [self::ERROR, 'failed', 'Сақлаб бўлмади: кутилмаган хато.'];
        }

        return ['company_id' => $id, 'name' => $name, 'result' => $result, 'reason' => $reason, 'message' => $message];
    }

    /** @param  array{candidates: list<array<string, mixed>>, dataset_updated_at: ?string}  $possible */
    private static function source(array $possible): string
    {
        $names = array_slice(array_values(array_unique(array_map('strval', array_column($possible['candidates'], 'name')))), 0, self::SOURCE_NAMES);
        $date = is_string($possible['dataset_updated_at'] ?? null) ? ' '.mb_substr($possible['dataset_updated_at'], 0, 16) : '';

        return mb_substr(
            'Шубҳали мослик одам томонидан кўриб чиқилди (оммавий): мос эмас — '.implode(', ', $names).'; OpenSanctions'.$date,
            0,
            SanctionsService::SOURCE_MAX,
        );
    }
}
