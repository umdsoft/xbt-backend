<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * The local copy of the OpenSanctions "sanctions" collection (OFAC, EU, UN, UK and other lists; CC BY-NC 4.0,
 * government non-commercial use) in config outreach.sanctions.path:
 *   targets.simple.csv  the last downloaded file,
 *   index.json          the SanctionsIndex built from it,
 *   state.json          version, date and counts of that data and the outcome of the last refresh (for the panel).
 * Files are written under unique *.part names and renamed, so a failed download never replaces good data.
 *
 * refresh(): index.json of the collection first (small, SanctionsRelease). The index in use of the same version →
 * `unchanged`. The same version held as CSV but its index missing, unreadable or of an older FORMAT → `rebuilt` from
 * that CSV. Otherwise the CSV is downloaded, at most once in MIN_HOURS_BETWEEN_DOWNLOADS (`recent`), and used only
 * when SanctionsRelease's checks pass (size, checksum, row count, share of companies, no drop of more than 10%).
 * usable(): the index while its data is at most max_age_days old; none at all is downloaded on demand (console only).
 */
final class SanctionsDataset
{
    public const DEFAULT_URL = 'https://data.opensanctions.org/datasets/latest/sanctions/targets.simple.csv';

    /** A new version is fetched at most once in this many hours (the daily 03:00 run always passes). */
    public const MIN_HOURS_BETWEEN_DOWNLOADS = 20;

    private const CSV = 'targets.simple.csv';

    private const INDEX = 'index.json';

    private const STATE = 'state.json';

    private const LOCK = 'outreach:sanctions-refresh';

    /** Longer than the download timeout plus the index build. */
    private const LOCK_SECONDS = 3600;

    private const MEMORY_LIMIT_MB = 512;

    /** @var list<string> temp files of the refresh in progress, removed when it fails */
    private array $parts = [];

    public function __construct(private readonly SanctionsDownloader $downloader) {}

    /**
     * @param  bool  $acceptDrop  a person checked a drop of more than 10% and accepts it for this run
     * @return array{outcome: string, detail: string} outcome: updated | rebuilt | unchanged | recent | busy | failed
     */
    public function refresh(Carbon $now, bool $acceptDrop = false): array
    {
        self::ensureMemory();
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return ['outcome' => 'busy', 'detail' => 'another refresh is running'];
        }
        $this->parts = [];
        try {
            $result = $this->update($now, $acceptDrop);
        } catch (SanctionsDataUnavailable|JsonException $e) {
            $result = ['outcome' => 'failed', 'detail' => mb_substr($e->getMessage(), 0, 300)];
            Log::warning('outreach.sanctions.refresh_failed', ['error' => $e->getMessage()]);
        } finally {
            foreach ($this->parts as $part) {
                @unlink($part); // renamed ones are gone already
            }
            $lock->release();
        }
        $this->writeState(['last_refresh' => ['at' => $now->toIso8601String()] + $result]);

        return $result;
    }

    /**
     * The index to screen with, or why there is none: `missing` (never downloaded, or the download failed) or
     * `stale` (its data is older than max_age_days). A missing index is downloaded first when $refreshIfMissing,
     * only from the console (a web request never starts a 74 MB download).
     */
    public function usable(Carbon $now, bool $refreshIfMissing = true): SanctionsIndex|string
    {
        self::ensureMemory();
        $index = SanctionsIndex::load($this->path(self::INDEX));
        if ($index === null && $refreshIfMissing && app()->runningInConsole()) {
            $this->refresh($now);
            $index = SanctionsIndex::load($this->path(self::INDEX));
        }
        if ($index === null) {
            return 'missing';
        }

        return $this->isFresh($index->updatedAt(), $now) ? $index : 'stale';
    }

    /** Data dated $updatedAt (OpenSanctions UTC, no zone) is at most max_age_days old. */
    public function isFresh(?string $updatedAt, Carbon $now): bool
    {
        try {
            $at = is_string($updatedAt) && $updatedAt !== '' ? Carbon::parse($updatedAt, 'UTC') : null;
        } catch (Throwable) {
            $at = null;
        }

        return $at !== null && $at->gte($now->copy()->subDays(self::maxAgeDays()));
    }

    public static function maxAgeDays(): int
    {
        return max(1, (int) config('outreach.sanctions.max_age_days', 3));
    }

    /**
     * @return array{version?: string, updated_at?: string, format?: int, downloaded_at?: string, entities?: int, names?: int, bytes?: int, last_refresh?: array{at: string, outcome: string, detail: string}}
     */
    public function state(): array
    {
        $raw = is_file($this->path(self::STATE)) ? @file_get_contents($this->path(self::STATE)) : false;
        $state = $raw === false ? null : json_decode($raw, true);

        return is_array($state) ? $state : [];
    }

    /** True when an index of this code's format is stored (state says so and the file is there). */
    public function hasIndex(): bool
    {
        $state = $this->state();

        return ($state['format'] ?? null) === SanctionsIndex::FORMAT && is_string($state['version'] ?? null)
            && is_file($this->path(self::INDEX));
    }

    /**
     * The index takes about 100 MB once its lookup maps are built (October 2026, growing with the lists); a CLI
     * memory_limit below MEMORY_LIMIT_MB (PHP's default is 128M) is raised for this process. Never lowered, never
     * in a web request.
     */
    private static function ensureMemory(): void
    {
        $limit = trim((string) ini_get('memory_limit'));
        if (! app()->runningInConsole() || $limit === '' || $limit === '-1') {
            return;
        }
        $bytes = (int) $limit * match (strtoupper(substr($limit, -1))) {
            'G' => 1024 ** 3, 'M' => 1024 ** 2, 'K' => 1024, default => 1,
        };
        if ($bytes < self::MEMORY_LIMIT_MB * 1024 ** 2) {
            ini_set('memory_limit', self::MEMORY_LIMIT_MB.'M');
        }
    }

    /**
     * @return array{outcome: string, detail: string}
     *
     * @throws SanctionsDataUnavailable|JsonException
     */
    private function update(Carbon $now, bool $acceptDrop): array
    {
        $fallback = (string) config('outreach.sanctions.url', self::DEFAULT_URL);
        $release = SanctionsRelease::fromIndexJson($this->downloader->json(self::indexUrl($fallback)), $fallback);
        $state = $this->state();
        $held = SanctionsIndex::load($this->path(self::INDEX));
        if ($held !== null && $held->version() === $release->version) {
            return ['outcome' => 'unchanged', 'detail' => "version {$release->version} is the current one"];
        }
        if (($state['version'] ?? null) === $release->version && is_file($this->path(self::CSV))) {
            // Same data, its index missing, unreadable or of an older FORMAT: rebuilt from the CSV we hold.
            $release->verifyFile($this->path(self::CSV));
            $index = $this->install($release, $this->path(self::CSV), $state, $acceptDrop, $now, (string) ($state['downloaded_at'] ?? $now->toIso8601String()));

            return ['outcome' => 'rebuilt', 'detail' => "version {$release->version}: {$index->entityCount()} entities, {$index->nameCount()} names"];
        }
        $last = isset($state['downloaded_at']) ? Carbon::parse($state['downloaded_at']) : null;
        if ($held !== null && $last !== null && $last->gt($now->copy()->subHours(self::MIN_HOURS_BETWEEN_DOWNLOADS))) {
            return ['outcome' => 'recent', 'detail' => "version {$release->version} waits: the last download was at {$state['downloaded_at']}"];
        }

        $maxBytes = max(1, (int) config('outreach.sanctions.max_bytes'));
        if ($release->size > $maxBytes) {
            throw new SanctionsDataUnavailable("the declared size of {$release->size} bytes is over the cap of {$maxBytes} bytes");
        }
        $csvPart = $this->part(self::CSV);
        $this->downloader->toFile($release->csvUrl, $csvPart, $maxBytes, max(1, (int) config('outreach.sanctions.timeout')));
        $release->verifyFile($csvPart);
        $index = $this->install($release, $csvPart, $state, $acceptDrop, $now, $now->toIso8601String());

        return ['outcome' => 'updated', 'detail' => "version {$release->version}: {$index->entityCount()} entities, {$index->nameCount()} names"];
    }

    /**
     * Builds and checks the index from a verified CSV, then puts both in place: index.json first (it is what
     * screening reads and carries its own version and date), then the CSV, then the state.
     *
     * @param  array<string, mixed>  $state
     *
     * @throws SanctionsDataUnavailable|JsonException
     */
    private function install(SanctionsRelease $release, string $csv, array $state, bool $acceptDrop, Carbon $now, string $downloadedAt): SanctionsIndex
    {
        $index = SanctionsIndex::fromCsv($csv, $release->version, $release->updatedAt);
        $release->verifyIndex($index, $state, $acceptDrop);
        $indexPart = $this->part(self::INDEX);
        $index->save($indexPart);
        $this->move($indexPart, self::INDEX);
        if ($csv !== $this->path(self::CSV)) {
            $this->move($csv, self::CSV);
        }
        $this->writeState([
            'version' => $release->version, 'updated_at' => $release->updatedAt, 'format' => SanctionsIndex::FORMAT,
            'downloaded_at' => $downloadedAt, 'entities' => $index->entityCount(), 'names' => $index->nameCount(),
            'bytes' => $release->size, 'built_at' => $now->toIso8601String(),
        ]);

        return $index;
    }

    /** index.json sits next to the CSV: .../datasets/latest/sanctions/index.json. */
    private static function indexUrl(string $csvUrl): string
    {
        return (string) preg_replace('~/[^/]*$~', '/index.json', $csvUrl);
    }

    /** @param  array<string, mixed>  $changes */
    private function writeState(array $changes): void
    {
        $part = $this->part(self::STATE);
        if (@file_put_contents($part, json_encode(array_merge($this->state(), $changes), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
            throw new SanctionsDataUnavailable('cannot write '.self::STATE);
        }
        $this->move($part, self::STATE);
    }

    /** A temp file name of its own, so two refreshes can never write or delete each other's files. */
    private function part(string $file): string
    {
        File::ensureDirectoryExists($this->dir());

        return $this->parts[] = $this->path($file.'.'.bin2hex(random_bytes(6)).'.part');
    }

    private function move(string $from, string $to): void
    {
        if (! @rename($from, $this->path($to))) {
            throw new SanctionsDataUnavailable("cannot replace {$to}");
        }
    }

    private function dir(): string
    {
        return rtrim((string) config('outreach.sanctions.path'), '/\\');
    }

    private function path(string $file): string
    {
        return $this->dir().DIRECTORY_SEPARATOR.$file;
    }
}
