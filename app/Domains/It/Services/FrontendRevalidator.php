<?php

declare(strict_types=1);

namespace App\Domains\It\Services;

use App\Domains\It\Jobs\PingFrontendRevalidate;
use Illuminate\Support\Facades\Cache;

/**
 * Debounced Nuxt revalidation (API-CONTRACT.md "Revalidation webhook").
 *
 * Tags of every write are collected in a cache set; the first write of a burst
 * schedules one PingFrontendRevalidate job `debounce_seconds` later, which
 * takes the whole set. A write that lands after the job took the set schedules
 * a new job (the "scheduled" marker is cleared under the same lock).
 *
 * No-op when IT_NUXT_REVALIDATE_URL is empty.
 */
final class FrontendRevalidator
{
    public const PENDING = 'it:revalidate:pending';

    public const SCHEDULED = 'it:revalidate:scheduled';

    private const MUTEX = 'it:revalidate:mutex';

    /** Above this many tags the job asks Nuxt to clear everything. */
    public const MAX_TAGS = 100;

    public static function enabled(): bool
    {
        return filled(config('it.revalidate.url'));
    }

    /** @param  list<string>  $tags */
    public function queue(array $tags): void
    {
        if (! self::enabled() || $tags === []) {
            return;
        }

        $debounce = max(1, (int) config('it.revalidate.debounce_seconds', 5));

        $schedule = Cache::lock(self::MUTEX, 10)->block(5, function () use ($tags, $debounce): bool {
            $this->merge($tags);

            return Cache::add(self::SCHEDULED, true, $debounce);
        });

        // Dispatched outside the lock: with the sync queue the job runs inline
        // and takes the same lock.
        if ($schedule) {
            PingFrontendRevalidate::dispatch()
                ->delay(now()->addSeconds($debounce))
                ->afterCommit();
        }
    }

    /**
     * Take (and clear) the pending tags; called by the job.
     *
     * @return list<string>
     */
    public function takePending(): array
    {
        return Cache::lock(self::MUTEX, 10)->block(5, function (): array {
            $tags = Cache::pull(self::PENDING, []);
            Cache::forget(self::SCHEDULED);

            return is_array($tags) ? array_values($tags) : [];
        });
    }

    /**
     * Put tags back after a failed ping, so the job's retry sends them again.
     *
     * @param  list<string>  $tags
     */
    public function restore(array $tags): void
    {
        Cache::lock(self::MUTEX, 10)->block(5, fn () => $this->merge($tags));
    }

    /** @param  list<string>  $tags */
    private function merge(array $tags): void
    {
        $pending = Cache::get(self::PENDING, []);
        $merged = array_values(array_unique([...(is_array($pending) ? $pending : []), ...$tags]));
        Cache::put(self::PENDING, $merged, now()->addDay());
    }
}
