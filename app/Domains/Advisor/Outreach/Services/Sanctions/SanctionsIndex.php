<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sanctions;

use JsonException;

/**
 * The compact local index of the OpenSanctions "sanctions" collection (brief 2026-10-01), built once per downloaded
 * targets.simple.csv and stored as JSON so a pipeline run never re-parses the 74 MB CSV.
 *
 * Only entities of SCHEMAS are kept. Persons are left out because our leads are companies; vessels, aircraft,
 * crypto wallets, securities and other assets are left out because they are not companies either and their names
 * (often single common words such as "ABRAU", "STAR") would only produce noise.
 *
 * Stored: per entity its id, caption, countries and source lists; per name or alias its normalised form
 * (SanctionsNames::normalise) and entity. The lookup maps (exact name, distinctive token, label join) are built
 * when the index is loaded.
 */
final class SanctionsIndex
{
    /** Raise when the stored layout or SanctionsNames::normalise() changes: an older index is then rebuilt. */
    public const FORMAT = 2; // 2: diacritics folded, connector words generic (review fix round 1)

    public const SCHEMAS = ['Company', 'Organization', 'LegalEntity', 'PublicBody'];

    private const REQUIRED_COLUMNS = ['id', 'schema', 'name', 'aliases', 'countries', 'dataset'];

    /**
     * The lookup maps, built on the first lookup (building and saving the index does not need them). A key found
     * once holds its name index as a plain int, a list only from the second: most keys are unique, and a one-element
     * array per key would triple the memory (about 105 000 names in October 2026).
     *
     * @var array{exact: array<string, int|list<int>>, postings: array<string, int|list<int>>, joined: array<string, int|list<int>>, counts: list<int>}|null
     */
    private ?array $maps = null;

    /**
     * @param  array{format: int, version: string, updated_at: string, rows?: int}  $meta
     * @param  array{ids: list<string>, captions: list<string>, countries: list<string>, datasets: list<string>}  $entities  multi-values joined with ";"
     * @param  list<string>  $names  normalised names and aliases
     * @param  list<int>  $nameEntity  name index => entity index
     */
    private function __construct(
        private readonly array $meta,
        private readonly array $entities,
        private readonly array $names,
        private readonly array $nameEntity,
    ) {}

    /**
     * Parses a downloaded targets.simple.csv (columns are found by their header names).
     *
     * @throws SanctionsDataUnavailable the file cannot be read or lacks a required column
     */
    public static function fromCsv(string $path, string $version, string $updatedAt): self
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new SanctionsDataUnavailable('cannot read the downloaded CSV');
        }
        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            $columns = is_array($header) ? array_flip(array_map(static fn ($h): string => trim((string) $h, "\u{FEFF} "), $header)) : [];
            $missing = array_diff(self::REQUIRED_COLUMNS, array_keys($columns));
            if ($missing !== []) {
                throw new SanctionsDataUnavailable('the CSV lacks the column(s) '.implode(', ', $missing));
            }
            [$entities, $names, $nameEntity, $rows] = self::rows($handle, $columns);
        } finally {
            fclose($handle);
        }

        return new self(['format' => self::FORMAT, 'version' => $version, 'updated_at' => $updatedAt, 'rows' => $rows], $entities, $names, $nameEntity);
    }

    /** The stored index, or null when it is missing, unreadable or of another FORMAT. */
    public static function load(string $path): ?self
    {
        $raw = is_file($path) ? @file_get_contents($path) : false;
        if ($raw === false) {
            return null;
        }
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($data) || ($data['meta']['format'] ?? null) !== self::FORMAT
            || ! is_string($data['meta']['version'] ?? null) || ! is_string($data['meta']['updated_at'] ?? null)
            || ! is_array($data['entities'] ?? null) || ! is_array($data['names'] ?? null) || ! is_array($data['name_entity'] ?? null)) {
            return null;
        }

        return new self($data['meta'], $data['entities'], $data['names'], $data['name_entity']);
    }

    /** @throws JsonException */
    public function save(string $path): void
    {
        $json = json_encode([
            'meta' => $this->meta, 'entities' => $this->entities, 'names' => $this->names, 'name_entity' => $this->nameEntity,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if (@file_put_contents($path, $json) === false) {
            throw new SanctionsDataUnavailable('cannot write the index');
        }
    }

    public function version(): string
    {
        return $this->meta['version'];
    }

    /** OpenSanctions' updated_at of the data (UTC, no zone), e.g. 2026-10-01T07:47:01. */
    public function updatedAt(): string
    {
        return $this->meta['updated_at'];
    }

    public function entityCount(): int
    {
        return count($this->entities['ids']);
    }

    /** Data rows of the CSV it was built from, every schema (persons included): compared with index.json target_count. */
    public function rowCount(): int
    {
        return (int) ($this->meta['rows'] ?? 0);
    }

    public function nameCount(): int
    {
        return count($this->names);
    }

    /** @return list<int> names equal to the normalised name */
    public function exact(string $normalised): array
    {
        return self::hits($this->maps()['exact'], $normalised);
    }

    /**
     * @param  list<string>  $tokens  distinctive tokens
     * @return list<int> names that contain every one of them
     */
    public function containingAll(array $tokens): array
    {
        $postings = $this->maps()['postings'];
        $lists = [];
        foreach ($tokens as $token) {
            $hits = self::hits($postings, $token);
            if ($hits === []) {
                return [];
            }
            $lists[] = $hits;
        }
        if ($lists === []) {
            return [];
        }
        usort($lists, static fn (array $a, array $b): int => count($a) <=> count($b));

        return array_values(count($lists) === 1 ? $lists[0] : array_intersect(...$lists));
    }

    /**
     * Names whose distinctive tokens (at least one) all appear among $tokens, with the number of them: the sanctioned
     * name inside ours.
     *
     * @param  list<string>  $tokens  distinctive tokens
     * @return array<int, int> name index => its number of distinctive tokens
     */
    public function containedIn(array $tokens): array
    {
        $maps = $this->maps();
        $hits = [];
        foreach ($tokens as $token) {
            foreach (self::hits($maps['postings'], $token) as $name) {
                $hits[$name] = ($hits[$name] ?? 0) + 1;
            }
        }

        return array_filter($hits, fn (int $count, int $name): bool => $count === ($maps['counts'][$name] ?? -1), ARRAY_FILTER_USE_BOTH);
    }

    /** @return list<int> names whose tokens, joined without spaces, equal the key */
    public function joined(string $key): array
    {
        return self::hits($this->maps()['joined'], $key);
    }

    public function distinctiveCount(int $name): int
    {
        return $this->maps()['counts'][$name] ?? 0;
    }

    /** @return array{entity_id: string, name: string, matched_name: string, datasets: list<string>, countries: list<string>} */
    public function describe(int $name): array
    {
        $entity = $this->nameEntity[$name];

        return [
            'entity_id' => $this->entities['ids'][$entity],
            'name' => $this->entities['captions'][$entity],
            'matched_name' => $this->names[$name],
            'datasets' => self::split($this->entities['datasets'][$entity]),
            'countries' => self::split($this->entities['countries'][$entity]),
        ];
    }

    /**
     * @param  resource  $handle
     * @param  array<string, int>  $col
     * @return array{0: array{ids: list<string>, captions: list<string>, countries: list<string>, datasets: list<string>}, 1: list<string>, 2: list<int>, 3: int}
     */
    private static function rows($handle, array $col): array
    {
        $entities = ['ids' => [], 'captions' => [], 'countries' => [], 'datasets' => []];
        [$names, $nameEntity, $rows] = [[], [], 0];
        $schemas = array_flip(self::SCHEMAS);
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $id = trim((string) ($row[$col['id']] ?? ''));
            $rows += $id !== '' ? 1 : 0;
            if ($id === '' || ! isset($schemas[(string) ($row[$col['schema']] ?? '')])) {
                continue;
            }
            $caption = trim((string) ($row[$col['name']] ?? ''));
            $seen = [];
            foreach ([$caption, ...explode(';', (string) ($row[$col['aliases']] ?? ''))] as $raw) {
                $normalised = SanctionsNames::normalise($raw);
                if ($normalised !== '' && ! isset($seen[$normalised])) {
                    $seen[$normalised] = true;
                }
            }
            if ($seen === []) {
                continue;
            }
            $entity = count($entities['ids']);
            $entities['ids'][] = $id;
            $entities['captions'][] = $caption;
            $entities['countries'][] = (string) ($row[$col['countries']] ?? '');
            $entities['datasets'][] = (string) ($row[$col['dataset']] ?? '');
            foreach (array_keys($seen) as $normalised) {
                $names[] = (string) $normalised;
                $nameEntity[] = $entity;
            }
        }

        return [$entities, $names, $nameEntity, $rows];
    }

    /** @return array{exact: array<string, int|list<int>>, postings: array<string, int|list<int>>, joined: array<string, int|list<int>>, counts: list<int>} */
    private function maps(): array
    {
        if ($this->maps !== null) {
            return $this->maps;
        }
        $maps = ['exact' => [], 'postings' => [], 'joined' => [], 'counts' => []];
        foreach ($this->names as $i => $name) {
            self::add($maps['exact'], $name, $i);
            $tokens = SanctionsNames::tokens($name);
            $distinctive = SanctionsNames::distinctive($tokens);
            $maps['counts'][$i] = count($distinctive);
            foreach ($distinctive as $token) {
                self::add($maps['postings'], $token, $i);
            }
            $all = implode('', $tokens);
            self::add($maps['joined'], $all, $i);
            $specific = SanctionsNames::specificJoin($tokens);
            if ($specific !== '' && $specific !== $all) {
                self::add($maps['joined'], $specific, $i);
            }
        }

        return $this->maps = $maps;
    }

    /** @param  array<string, int|list<int>>  $map */
    private static function add(array &$map, string $key, int $name): void
    {
        if (! isset($map[$key])) {
            $map[$key] = $name;
        } elseif (is_int($map[$key])) {
            $map[$key] = [$map[$key], $name];
        } else {
            $map[$key][] = $name;
        }
    }

    /**
     * @param  array<string, int|list<int>>  $map
     * @return list<int>
     */
    private static function hits(array $map, string $key): array
    {
        $hit = $map[$key] ?? [];

        return is_int($hit) ? [$hit] : $hit;
    }

    /** @return list<string> */
    private static function split(string $multi): array
    {
        return array_values(array_filter(array_map('trim', explode(';', $multi)), static fn (string $v): bool => $v !== ''));
    }
}
