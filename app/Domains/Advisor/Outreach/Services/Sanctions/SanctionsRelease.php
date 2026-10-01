<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

/**
 * One published version of the OpenSanctions "sanctions" collection, as its index.json describes it, and the
 * checks a download and the index built from it must pass before they are used (review fix round 1, I1: fail
 * closed — a file that cannot be verified never screens a lead; the previous good index stays in use until it is
 * stale):
 * - index.json must give updated_at, a checksum of targets.simple.csv (SHA-1, or SHA-256 should they switch), its
 *   size and target_count; any of them missing refuses the version before anything is downloaded;
 * - the downloaded bytes must equal the declared size and hash to the checksum;
 * - the CSV's data rows (every schema, persons included) must be within ROW_TOLERANCE of target_count, which counts
 *   the same targets; and the companies, organisations, legal entities and public bodies kept from them must be at
 *   least MIN_KEPT_SHARE of target_count (34% in October 2026: a renamed schema would drop it far below);
 * - the new index may not have more than MAX_DROP fewer entities or names than the index in use, unless a person
 *   accepts the drop once (outreach:sanctions-refresh --accept-drop).
 */
final class SanctionsRelease
{
    public const ROW_TOLERANCE = 0.01;

    public const MIN_KEPT_SHARE = 0.15;

    public const MAX_DROP = 0.10;

    private const CSV = 'targets.simple.csv';

    private function __construct(
        public readonly string $version,
        public readonly string $updatedAt,
        public readonly string $csvUrl,
        public readonly string $algorithm,
        public readonly string $checksum,
        public readonly int $size,
        public readonly int $targetCount,
    ) {}

    /**
     * @param  array<string, mixed>  $json  the collection's index.json
     * @param  string  $fallbackUrl  the configured CSV URL, used when index.json lists no targets.simple.csv URL
     *
     * @throws SanctionsDataUnavailable
     */
    public static function fromIndexJson(array $json, string $fallbackUrl): self
    {
        $updatedAt = $json['updated_at'] ?? null;
        if (! is_string($updatedAt) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $updatedAt) !== 1) {
            throw new SanctionsDataUnavailable('index.json has no valid updated_at');
        }
        $version = is_string($json['version'] ?? null) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $json['version']) === 1
            ? $json['version'] : $updatedAt;
        $resource = collect(is_array($json['resources'] ?? null) ? $json['resources'] : [])
            ->first(fn ($r): bool => is_array($r) && ($r['name'] ?? null) === self::CSV);
        $resource = is_array($resource) ? $resource : [];
        $url = is_string($resource['url'] ?? null) ? $resource['url'] : $fallbackUrl;
        if (! SanctionsDownloader::allowed($url)) {
            throw new SanctionsDataUnavailable("refused CSV URL {$url}: only https://".SanctionsDownloader::HOST.' is fetched');
        }
        $checksum = strtolower(is_string($resource['checksum'] ?? null) ? $resource['checksum'] : '');
        $algorithm = match (1) {
            preg_match('/^[0-9a-f]{40}$/', $checksum) => 'sha1',
            preg_match('/^[0-9a-f]{64}$/', $checksum) => 'sha256',
            default => throw new SanctionsDataUnavailable('index.json gives no verifiable checksum of '.self::CSV.' (SHA-1 or SHA-256 expected)'),
        };
        $size = $resource['size'] ?? null;
        if (! is_int($size) || $size <= 0) {
            throw new SanctionsDataUnavailable('index.json gives no size of '.self::CSV);
        }
        $targets = $json['target_count'] ?? null;
        if (! is_int($targets) || $targets <= 0) {
            throw new SanctionsDataUnavailable('index.json gives no target_count');
        }

        return new self($version, $updatedAt, $url, $algorithm, $checksum, $size, $targets);
    }

    /** @throws SanctionsDataUnavailable the file is not the one index.json describes */
    public function verifyFile(string $path): void
    {
        $bytes = (int) @filesize($path);
        if ($bytes !== $this->size) {
            throw new SanctionsDataUnavailable("got {$bytes} bytes, index.json declared {$this->size}: truncated or changed");
        }
        if (! hash_equals($this->checksum, (string) @hash_file($this->algorithm, $path))) {
            throw new SanctionsDataUnavailable("{$this->algorithm} checksum mismatch: the file is not the one index.json describes");
        }
    }

    /**
     * @param  array{entities?: int, names?: int}  $previous  counts of the index in use (state.json)
     *
     * @throws SanctionsDataUnavailable
     */
    public function verifyIndex(SanctionsIndex $index, array $previous, bool $acceptDrop): void
    {
        $rows = $index->rowCount();
        if (abs($rows - $this->targetCount) > $this->targetCount * self::ROW_TOLERANCE) {
            throw new SanctionsDataUnavailable("parsed {$rows} rows, index.json target_count is {$this->targetCount}: the file format may have changed");
        }
        $entities = $index->entityCount();
        if ($entities < $this->targetCount * self::MIN_KEPT_SHARE) {
            throw new SanctionsDataUnavailable("only {$entities} companies or organisations in {$this->targetCount} targets (expected at least "
                .(int) (self::MIN_KEPT_SHARE * 100).'%): a schema may have been renamed');
        }
        if ($acceptDrop) {
            return;
        }
        foreach (['entities' => $entities, 'names' => $index->nameCount()] as $what => $now) {
            $before = (int) ($previous[$what] ?? 0);
            if ($before > 0 && $now < $before * (1 - self::MAX_DROP)) {
                throw new SanctionsDataUnavailable("{$what} fell from {$before} to {$now}, more than ".(int) (self::MAX_DROP * 100)
                    .'%: a list may be missing from this export (a person may accept it: outreach:sanctions-refresh --accept-drop)');
            }
        }
    }
}
