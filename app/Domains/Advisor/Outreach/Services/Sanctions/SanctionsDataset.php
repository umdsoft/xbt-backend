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
 * Files are written as *.part and renamed, so a failed download never replaces good data.
 *
 * refresh(): index.json of the collection first (small); the CSV only when its version differs from ours, at most
 * once in MIN_HOURS_BETWEEN_DOWNLOADS, within the size cap, and only if its SHA-1 matches the index's checksum.
 * usable(): the index while its data is at most max_age_days old; none at all is downloaded on demand.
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

    public function __construct(private readonly SanctionsDownloader $downloader) {}

    /** @return array{outcome: string, detail: string} outcome: updated | unchanged | recent | busy | failed */
    public function refresh(Carbon $now): array
    {
        self::ensureMemory();
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return ['outcome' => 'busy', 'detail' => 'another refresh is running'];
        }
        try {
            $result = $this->download($now);
        } catch (SanctionsDataUnavailable|JsonException $e) {
            $this->removeParts();
            $result = ['outcome' => 'failed', 'detail' => mb_substr($e->getMessage(), 0, 300)];
            Log::warning('outreach.sanctions.refresh_failed', ['error' => $e->getMessage()]);
        } finally {
            $lock->release();
        }
        $this->writeState(['last_refresh' => ['at' => $now->toIso8601String()] + $result]);

        return $result;
    }

    /**
     * The index to screen with, or why there is none: `missing` (never downloaded, or the download failed) or
     * `stale` (its data is older than max_age_days). A missing index is downloaded first when $refreshIfMissing.
     */
    public function usable(Carbon $now, bool $refreshIfMissing = true): SanctionsIndex|string
    {
        self::ensureMemory();
        $index = SanctionsIndex::load($this->path(self::INDEX));
        if ($index === null && $refreshIfMissing) {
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
     * The index takes about 100 MB once its lookup maps are built (October 2026, growing with the lists); a CLI
     * memory_limit below MEMORY_LIMIT_MB (PHP's default is 128M) is raised for this process. Never lowered.
     */
    private static function ensureMemory(): void
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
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
     * @return array{outcome: string, detail: string}
     *
     * @throws SanctionsDataUnavailable|JsonException
     */
    private function download(Carbon $now): array
    {
        $meta = $this->meta($this->downloader->json(self::indexUrl((string) config('outreach.sanctions.url', self::DEFAULT_URL))));
        $state = $this->state();
        if ($this->hasIndex() && $state['version'] === $meta['version']) {
            return ['outcome' => 'unchanged', 'detail' => "version {$meta['version']} is the current one"];
        }
        $last = isset($state['downloaded_at']) ? Carbon::parse($state['downloaded_at']) : null;
        if ($this->hasIndex() && $last !== null && $last->gt($now->copy()->subHours(self::MIN_HOURS_BETWEEN_DOWNLOADS))) {
            return ['outcome' => 'recent', 'detail' => "version {$meta['version']} waits: the last download was at {$state['downloaded_at']}"];
        }

        $maxBytes = max(1, (int) config('outreach.sanctions.max_bytes'));
        if ($meta['size'] !== null && $meta['size'] > $maxBytes) {
            throw new SanctionsDataUnavailable("the declared size of {$meta['size']} bytes is over the cap of {$maxBytes} bytes");
        }
        File::ensureDirectoryExists($this->dir());
        $csvPart = $this->path(self::CSV.'.part');
        $bytes = $this->downloader->toFile($meta['csv_url'], $csvPart, $maxBytes, max(1, (int) config('outreach.sanctions.timeout')));
        if ($meta['checksum'] !== null && ! hash_equals($meta['checksum'], (string) sha1_file($csvPart))) {
            throw new SanctionsDataUnavailable('checksum mismatch: the file is not the one index.json describes');
        }
        $index = SanctionsIndex::fromCsv($csvPart, $meta['version'], $meta['updated_at']);
        if ($index->entityCount() === 0) {
            throw new SanctionsDataUnavailable('the CSV holds no company or organisation');
        }
        $index->save($this->path(self::INDEX.'.part'));
        // index.json first: it is what screening reads and it carries its own version and date. Should the CSV
        // rename fail after it, the state keeps the old version and the next refresh downloads again.
        $this->move(self::INDEX.'.part', self::INDEX);
        $this->move(self::CSV.'.part', self::CSV);
        $this->writeState([
            'version' => $meta['version'], 'updated_at' => $meta['updated_at'], 'format' => SanctionsIndex::FORMAT,
            'downloaded_at' => $now->toIso8601String(), 'entities' => $index->entityCount(), 'names' => $index->nameCount(),
            'bytes' => $bytes,
        ]);

        return ['outcome' => 'updated', 'detail' => "version {$meta['version']}: {$index->entityCount()} entities, {$index->nameCount()} names"];
    }

    /**
     * @param  array<string, mixed>  $json  the collection's index.json
     * @return array{version: string, updated_at: string, csv_url: string, checksum: ?string, size: ?int}
     *
     * @throws SanctionsDataUnavailable
     */
    private function meta(array $json): array
    {
        $updatedAt = $json['updated_at'] ?? null;
        if (! is_string($updatedAt) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $updatedAt) !== 1) {
            throw new SanctionsDataUnavailable('index.json has no valid updated_at');
        }
        $version = is_string($json['version'] ?? null) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $json['version']) === 1
            ? $json['version'] : $updatedAt;
        $resource = collect(is_array($json['resources'] ?? null) ? $json['resources'] : [])
            ->first(fn ($r): bool => is_array($r) && ($r['name'] ?? null) === self::CSV);
        $url = is_array($resource) && is_string($resource['url'] ?? null) ? $resource['url'] : (string) config('outreach.sanctions.url', self::DEFAULT_URL);
        if (! SanctionsDownloader::allowed($url)) {
            throw new SanctionsDataUnavailable("refused CSV URL {$url}: only https://".SanctionsDownloader::HOST.' is fetched');
        }
        $checksum = is_array($resource) && is_string($resource['checksum'] ?? null) ? strtolower($resource['checksum']) : null;
        $size = is_array($resource) && is_int($resource['size'] ?? null) ? $resource['size'] : null;

        return [
            'version' => $version, 'updated_at' => $updatedAt, 'csv_url' => $url,
            'checksum' => $checksum !== null && preg_match('/^[0-9a-f]{40}$/', $checksum) === 1 ? $checksum : null,
            'size' => $size,
        ];
    }

    /** index.json sits next to the CSV: .../datasets/latest/sanctions/index.json. */
    private static function indexUrl(string $csvUrl): string
    {
        return (string) preg_replace('~/[^/]*$~', '/index.json', $csvUrl);
    }

    /** @param  array<string, mixed>  $changes */
    private function writeState(array $changes): void
    {
        File::ensureDirectoryExists($this->dir());
        $part = $this->path(self::STATE.'.part');
        if (@file_put_contents($part, json_encode(array_merge($this->state(), $changes), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
            throw new SanctionsDataUnavailable('cannot write '.self::STATE);
        }
        $this->move(self::STATE.'.part', self::STATE);
    }

    private function move(string $from, string $to): void
    {
        if (! @rename($this->path($from), $this->path($to))) {
            throw new SanctionsDataUnavailable("cannot replace {$to}");
        }
    }

    private function removeParts(): void
    {
        foreach (glob($this->path('*.part')) ?: [] as $part) {
            @unlink($part);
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
