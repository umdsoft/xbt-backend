<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Reconcile;

/**
 * What one outreach:reconcile-undelivered run did (or, in a dry run, would do): one row per letter cancelled, draft
 * written, lead reset or decision taken, counted by action, by step and by country.
 */
final class ReconcileReport
{
    /** Actions that change something; every other action is a decision that changes nothing. */
    public const CHANGES = [
        LeadPlan::UNDELIVERED, LeadPlan::SUPERSEDED, LeadPlan::NO_PORTAL_LINK, LeadPlan::FOLLOW_UP_DRAFT,
        LeadPlan::RESET, LeadPlan::RESET_PERSON_DRAFTS,
    ];

    /** @var list<array{company: string, country: string, email: string, step: string, action: string}> */
    private array $rows = [];

    /** @var list<array{company_id: string, error: string}> */
    private array $errors = [];

    /** @param  list<array{company: string, country: string, email: string, step: string, action: string}>  $rows */
    public function add(array $rows): void
    {
        $this->rows = [...$this->rows, ...$rows];
    }

    public function error(string $companyId, string $message): void
    {
        $this->errors[] = ['company_id' => $companyId, 'error' => mb_substr($message, 0, 300)];
    }

    /** @return list<array{company_id: string, error: string}> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function changes(): int
    {
        return count(array_filter($this->rows, static fn (array $r): bool => in_array($r['action'], self::CHANGES, true)));
    }

    /** @return array<string, int> action => rows, the changes first */
    public function byAction(): array
    {
        $counts = array_count_values(array_column($this->rows, 'action'));
        uksort($counts, static fn (string $a, string $b): int => [self::rank($a), $a] <=> [self::rank($b), $b]);

        return $counts;
    }

    /** @return array<string, array<string, int>> action => step ("1".."3", "-" for a lead) => rows */
    public function byStep(): array
    {
        return $this->crossTab('step');
    }

    /** @return array<string, array<string, int>> action => country code => rows */
    public function byCountry(): array
    {
        return $this->crossTab('country');
    }

    /**
     * Up to $size rows taken in turn from each action, so every kind of change shows.
     *
     * @return list<array{company: string, country: string, email: string, step: string, action: string}>
     */
    public function sample(int $size = 20): array
    {
        $byAction = [];
        foreach ($this->rows as $row) {
            $byAction[$row['action']][] = $row;
        }
        $byAction = array_replace(array_intersect_key(array_flip(array_keys($this->byAction())), $byAction), $byAction);

        $out = [];
        for ($i = 0; count($out) < $size; $i++) {
            $added = false;
            foreach ($byAction as $rows) {
                if (isset($rows[$i]) && count($out) < $size) {
                    $out[] = $rows[$i];
                    $added = true;
                }
            }
            if (! $added) {
                break;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> the summary audit payload */
    public function toPayload(): array
    {
        return [
            'by_action' => $this->byAction(),
            'by_step' => $this->byStep(),
            'by_country' => $this->byCountry(),
            'errors' => $this->errors,
        ];
    }

    /** @return array<string, array<string, int>> */
    private function crossTab(string $column): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            $out[$row['action']][$row[$column]] = ($out[$row['action']][$row[$column]] ?? 0) + 1;
        }
        foreach ($out as &$counts) {
            ksort($counts);
        }
        unset($counts);

        return array_replace(array_intersect_key(array_flip(array_keys($this->byAction())), $out), $out);
    }

    private static function rank(string $action): int
    {
        $rank = array_search($action, self::CHANGES, true);

        return $rank === false ? count(self::CHANGES) : $rank;
    }
}
