<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Reconcile\DeliveredFile;
use App\Domains\Advisor\Outreach\Services\Reconcile\ReconcileReport;
use App\Domains\Advisor\Outreach\Services\Reconcile\ReconcileWindow;
use App\Domains\Advisor\Outreach\Services\Reconcile\UndeliveredReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Throwable;

/**
 * One-off (2026-10-09): the mail server reached the internet only through the prod server, whose public address was
 * gone from 2026-09-30 until the fix, yet every letter it accepted was marked sent. This makes the CRM tell the truth
 * (UndeliveredReconciler / LeadPlanner): undelivered letters are cancelled with their sent_at kept, a lead no letter
 * reached goes back to verified for a fresh series, a delivered first letter gets ONE follow-up draft with the portal
 * link at its real cadence, and no approved text without the link is left to go out. Drafts only — a person approves
 * every letter. `--dry-run` prints the same counts and changes nothing. Running it again changes nothing.
 */
final class ReconcileUndeliveredCommand extends Command
{
    protected $signature = 'outreach:reconcile-undelivered
        {--from=2026-09-30T03:04:30+05:00 : The last real delivery (start of the outage window, inclusive)}
        {--to= : The network fix (end of the window, exclusive); required}
        {--delivered-file= : Message-IDs released by hand after the fix, under "# delivered" / "# bounced"; required}
        {--cancel-only=IN : Comma-separated country codes whose letters are only cancelled (never redrafted or reset)}
        {--dry-run : Print what would change and change nothing}';

    protected $description = 'Outreach: cancel the letters the mail server never delivered and prepare them again for approval.';

    public function handle(UndeliveredReconciler $reconciler): int
    {
        try {
            $window = $this->window();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        $now = Carbon::now();

        $this->line(($dryRun ? 'Dry run, nothing is changed. ' : '')
            .'Window ['.$window->from->toIso8601String().', '.$window->to->toIso8601String().'), now '.$now->copy()->setTimezone($window->to->getTimezone())->toIso8601String().'.');
        $this->line('Delivered file: '.count($window->deliveredIds()).' delivered, '.(count($window->listedIds()) - count($window->deliveredIds()))
            .' bounced; '.$reconciler->knownIds($window).' of '.count($window->listedIds()).' found in the CRM. Cancel only: '
            .($window->cancelOnly === [] ? '-' : implode(', ', $window->cancelOnly)).'.');

        try {
            $report = $reconciler->run($window, $dryRun, $now);
        } catch (Throwable $e) {
            $this->error('Stopped: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->print($report, $dryRun);
        $left = $reconciler->withoutLink();
        $this->line($dryRun
            ? "Now {$left['approved']} approved letters and {$left['draft']} drafts not sent yet lack the portal link; the run cancels the approved ones of the leads letters may go to."
            : "Left without the portal link: {$left['approved']} approved letters (leads letters may not go to, cancel-only countries) and {$left['draft']} drafts (a person approves, edits or rejects them).");

        return $report->errors() === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @throws InvalidArgumentException */
    private function window(): ReconcileWindow
    {
        $to = trim((string) $this->option('to'));
        $file = trim((string) $this->option('delivered-file'));
        if ($to === '') {
            throw new InvalidArgumentException('--to is required: the moment the network was fixed, e.g. 2026-10-09T13:15:00+05:00.');
        }
        if ($file === '') {
            throw new InvalidArgumentException('--delivered-file is required: the Message-IDs released by hand after the fix.');
        }
        $codes = array_values(array_filter(array_map(static fn (string $c): string => strtoupper(trim($c)), explode(',', (string) $this->option('cancel-only')))));
        foreach ($codes as $code) {
            if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
                throw new InvalidArgumentException("--cancel-only: not a country code: {$code}");
            }
        }
        $ids = DeliveredFile::parse($file);

        return new ReconcileWindow(self::moment((string) $this->option('from'), '--from'), self::moment($to, '--to'), $ids['delivered'], $ids['bounced'], $codes);
    }

    private static function moment(string $value, string $option): Carbon
    {
        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw new InvalidArgumentException("{$option}: not a date and time: {$value}");
        }
    }

    private function print(ReconcileReport $report, bool $dryRun): void
    {
        $byAction = $report->byAction();
        if ($byAction === [] && $report->errors() === []) {
            $this->line('Nothing to reconcile.');

            return;
        }

        $this->line('By action:');
        $this->table(['action', 'rows'], array_map(null, array_keys($byAction), array_values($byAction)));
        $this->crossTable('By action and step:', 'step', $report->byStep());
        $this->crossTable('By action and country:', 'country', $report->byCountry());
        $this->line('Sample:');
        $this->table(['company', 'country', 'contact email', 'step', 'action'], array_map('array_values', $report->sample(20)));

        foreach ($report->errors() as $error) {
            $this->error("Lead {$error['company_id']} was left as it was: {$error['error']}");
        }
        $this->line(($dryRun ? 'Would change ' : 'Changed ').$report->changes().' (letters cancelled, drafts written, leads reset).');
    }

    /** @param  array<string, array<string, int>>  $counts */
    private function crossTable(string $title, string $label, array $counts): void
    {
        $columns = [];
        foreach ($counts as $row) {
            $columns = array_unique([...$columns, ...array_map('strval', array_keys($row))]);
        }
        sort($columns);
        $this->line($title);
        $this->table(['action \\ '.$label, ...$columns], array_map(
            static fn (string $action): array => [$action, ...array_map(static fn (string $c): int => $counts[$action][$c] ?? 0, $columns)],
            array_keys($counts),
        ));
    }
}
