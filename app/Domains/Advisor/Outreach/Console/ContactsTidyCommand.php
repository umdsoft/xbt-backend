<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Tidy\ContactsTidy;
use App\Domains\Advisor\Outreach\Services\Tidy\TidyReopener;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The nightly tidy of «Топилди» (owner decision 2026-09-30): leads in «Топилди» for 3 or more days without a verified
 * email get one from their own website, or are archived as closed_no_contact («Контакт йўқ»). Scheduled daily at
 * 01:00 Asia/Tashkent (routes/console.php); on unless OUTREACH_TIDY_ENABLED=false. Takes at most
 * outreach.tidy.batch leads and starts none after outreach.tidy.minutes; the rest wait for the next night.
 * Only one run at a time, also when started by hand next to the scheduler. Never drafts, approves or sends.
 * `--now` (owner request 2026-10-16) also takes leads younger than 3 days for this run only; a young lead is archived
 * only when its site was read and shows no email, every unsure case leaves it in found. `--batch=N` overrides
 * outreach.tidy.batch for this run.
 * `--reopen-since="YYYY-MM-DD HH:MM"` (Asia/Tashkent) undoes a bad night instead of running: every lead the tidy
 * archived since then goes back to found (TidyReopener); with `--dry-run` it only lists them.
 */
final class ContactsTidyCommand extends Command
{
    private const LOCK = 'outreach:contacts-tidy';

    /** The last lead may start just before the budget ends and read for 30 s more, plus its DNS lookups. */
    private const LOCK_MARGIN_MINUTES = 30;

    protected $signature = 'outreach:contacts-tidy
        {--reopen-since= : Instead of a run: move every lead the tidy archived since "YYYY-MM-DD HH:MM" (Asia/Tashkent) back to found}
        {--dry-run : With --reopen-since: only list those leads}
        {--now : This run only: also leads in «Топилди» for less than 3 days (archived only on a readable site without an email)}
        {--batch= : This run only: at most N leads instead of OUTREACH_TIDY_BATCH}';

    protected $description = 'Outreach: find an email on the site of «Топилди» leads without one, or archive them (closed_no_contact).';

    public function handle(ContactsTidy $tidy, TidyReopener $reopener): int
    {
        $since = $this->option('reopen-since');
        if ($since !== null) {
            return $this->reopen($reopener, (string) $since, (bool) $this->option('dry-run'));
        }
        if ((bool) $this->option('dry-run')) {
            // There is no preview of a tidy run: refusing is safer than archiving what the operator meant to preview.
            $this->error('--dry-run only works with --reopen-since; a tidy run has no dry run.');

            return self::FAILURE;
        }

        $batch = $this->batch();
        if ($batch === null) {
            $this->error('--batch must be a whole number of 1 or more.');

            return self::FAILURE;
        }

        if (! (bool) config('outreach.tidy.enabled')) {
            $this->line('Contacts tidy is off (OUTREACH_TIDY_ENABLED).');

            return self::SUCCESS;
        }

        $minutes = self::minutes();
        $lock = Cache::lock(self::LOCK, ($minutes + self::LOCK_MARGIN_MINUTES) * 60);
        if (! $lock->get()) {
            $this->line('Another contacts tidy run is in progress.');

            return self::SUCCESS;
        }

        try {
            $summary = $tidy->run($batch, Carbon::now()->addMinutes($minutes), (bool) $this->option('now'));
        } finally {
            $lock->release();
        }

        $this->line($summary->line());
        Log::info('outreach.tidy.finished', $summary->toArray());

        return self::SUCCESS;
    }

    /** --batch for this run, else the setting; null when --batch is not a whole number of 1 or more. */
    private function batch(): ?int
    {
        $option = $this->option('batch');
        if ($option === null) {
            return max(1, (int) config('outreach.tidy.batch'));
        }

        return preg_match('/^[1-9]\d{0,5}$/', (string) $option) === 1 ? (int) $option : null;
    }

    /** Undo a bad night: works whether the tidy is enabled or not. */
    private function reopen(TidyReopener $reopener, string $since, bool $dryRun): int
    {
        $at = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $since) === 1
            ? Carbon::createFromFormat('Y-m-d H:i', $since, ContactsTidy::TIMEZONE)
            : null;
        if (! $at instanceof Carbon || $at->format('Y-m-d H:i') !== $since) {
            $this->error('--reopen-since must be "YYYY-MM-DD HH:MM" (Asia/Tashkent), e.g. "2026-10-01 00:30".');

            return self::FAILURE;
        }

        $candidates = $reopener->candidates($at);
        $what = count($candidates).' '.(count($candidates) === 1 ? 'lead' : 'leads')." the tidy archived since {$since} (Asia/Tashkent)";
        if ($dryRun) {
            $this->line("Would reopen {$what}:");
            foreach ($candidates as $c) {
                $this->line("  {$c['company']->name} ({$c['company']->domain}): {$c['reason']}");
            }

            return self::SUCCESS;
        }

        $reopened = $reopener->reopen($candidates);
        $this->line("Reopened {$reopened} ".($reopened === 1 ? 'lead' : 'leads')." the tidy archived since {$since} (Asia/Tashkent).");
        Log::info('outreach.tidy.reopened', ['since' => $since, 'reopened' => $reopened, 'candidates' => count($candidates)]);

        return self::SUCCESS;
    }

    /** The wall-clock budget; at least one minute, so a bad setting never makes the run a no-op. */
    public static function minutes(): int
    {
        return max(1, (int) config('outreach.tidy.minutes'));
    }

    /** Minutes the scheduler's overlap mutex lives: longer than the longest run. */
    public static function overlapMinutes(): int
    {
        return self::minutes() + self::LOCK_MARGIN_MINUTES;
    }
}
