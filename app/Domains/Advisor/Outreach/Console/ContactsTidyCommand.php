<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Console;

use App\Domains\Advisor\Outreach\Services\Tidy\ContactsTidy;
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
 */
final class ContactsTidyCommand extends Command
{
    private const LOCK = 'outreach:contacts-tidy';

    /** The last lead may start just before the budget ends and read for 30 s more, plus its DNS lookups. */
    private const LOCK_MARGIN_MINUTES = 30;

    protected $signature = 'outreach:contacts-tidy';

    protected $description = 'Outreach: find an email on the site of «Топилди» leads without one, or archive them (closed_no_contact).';

    public function handle(ContactsTidy $tidy): int
    {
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
            $summary = $tidy->run(max(1, (int) config('outreach.tidy.batch')), Carbon::now()->addMinutes($minutes));
        } finally {
            $lock->release();
        }

        $this->line($summary->line());
        Log::info('outreach.tidy.finished', $summary->toArray());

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
