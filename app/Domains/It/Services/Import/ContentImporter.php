<?php

declare(strict_types=1);

namespace App\Domains\It\Services\Import;

use App\Domains\It\Models\Fact;
use App\Domains\It\Models\Faq;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Models\Page;
use App\Domains\It\Models\Section;
use App\Domains\It\Services\ContentChangeNotifier;
use App\Domains\It\Support\ContentStatus;
use App\Domains\It\Support\FactSourceMeta;
use App\Domains\It\Support\FactValueParser;
use App\Domains\It\Support\LocalizedText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Seeds the CMS from the content repo (CONTENT-MODEL.md):
 *   facts.yaml        -> it.facts          (key: fact id)
 *   pages/<slug>.yaml -> it.pages/sections (key: slug, page + section key)
 *   faq.yaml          -> it.faqs           (key: faq key)
 *   images.yaml       -> it.media_assets   (key: image key, disk `static`)
 *
 * Idempotent upsert: a row is written only when a seeded field really differs
 * (jsonb key order is ignored), so a re-run reports `unchanged`. Missing files
 * are skipped with a warning (other teams are still writing them). A bad row
 * is skipped with a warning; the rest of the file still imports.
 *
 * Fact values: `value` is copied to en/ru/uz on first import; later imports
 * only reset the translations when the English value itself changed, so CMS
 * translations of an unchanged value survive.
 *
 * Seeded fields overwrite CMS edits of the same fields (the YAML is the seed;
 * after launch the CMS is the source of truth — do not re-run blindly).
 */
final class ContentImporter
{
    public const PARTS = ['facts', 'pages', 'faq', 'images'];

    public function __construct(private readonly ContentChangeNotifier $notifier) {}

    /**
     * @param  list<string>  $only  subset of PARTS (empty = all)
     * @return list<ImportReport>
     */
    public function run(string $root, array $only = [], bool $dryRun = false): array
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $parts = $only === [] ? self::PARTS : array_values(array_intersect(self::PARTS, $only));

        $db = DB::connection('it');
        $db->beginTransaction();

        try {
            $reports = $this->notifier->quietly(fn (): array => $this->importParts($root, $parts));
        } catch (\Throwable $e) {
            $db->rollBack();

            throw $e;
        }

        if ($dryRun) {
            $db->rollBack();

            return $reports;
        }

        $db->commit();

        foreach ($reports as $report) {
            if ($report->changed()) {
                $this->notifier->changedEverything();
                break;
            }
        }

        return $reports;
    }

    /**
     * @param  list<string>  $parts
     * @return list<ImportReport>
     */
    private function importParts(string $root, array $parts): array
    {
        $reports = [];

        foreach ($parts as $part) {
            match ($part) {
                'facts' => $reports[] = $this->importFacts($root.'/facts.yaml'),
                'pages' => array_push($reports, ...$this->importPages($root.'/pages')),
                'faq' => $reports[] = $this->importFaq($root.'/faq.yaml'),
                'images' => $reports[] = $this->importImages($root.'/images.yaml'),
            };
        }

        return $reports;
    }

    // ---------------------------------------------------------------- facts

    private function importFacts(string $file): ImportReport
    {
        $report = new ImportReport('facts');
        $rows = $this->readList($file, $report);
        $sources = $this->sourceMeta(dirname($file).'/sources.yaml', $report);

        foreach ($rows as $i => $row) {
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            if (! is_string($id) || $id === '' || ! array_key_exists('value', $row)) {
                $report->warn("facts.yaml #{$i}: missing id or value — skipped");
                $report->record('skipped');

                continue;
            }

            $this->guard($report, "fact {$id}", function () use ($row, $id, $i, $report, $sources): void {
                $fact = Fact::query()->find($id) ?? new Fact(['id' => $id]);
                $value = $this->scalarText($row['value']);
                $status = ($row['status'] ?? 'unverified') === 'verified' ? ContentStatus::PUBLISHED : ContentStatus::UNVERIFIED;

                $fact->value = $this->factValue($fact, $value, $row['value_l10n'] ?? null);

                $source = $this->nullableText($row['source'] ?? null);
                $this->assign($fact, [
                    'label' => LocalizedText::normalize($row['label'] ?? null),
                    'quote' => $this->nullableText($row['quote'] ?? null),
                    'source' => $source,
                    // Explicit values win; otherwise derived like the frontend snapshot does.
                    'source_title' => $this->nullableText($row['source_title'] ?? null) ?? $sources->title($source),
                    'source_url' => $this->nullableText($row['source_url'] ?? null) ?? FactSourceMeta::url($source),
                    'valid_as_of' => $this->nullableText($row['valid_as_of'] ?? null),
                    'scope' => $this->nullableText($row['scope'] ?? null),
                    'category' => $this->nullableText($row['category'] ?? null),
                    'region' => $this->nullableText($row['region'] ?? null),
                    'notes' => $this->nullableText($row['notes'] ?? null),
                    'status' => $status,
                    'sort' => ($i + 1) * 10,
                ]);

                // Derived columns may lag behind a parser change: force a re-derive.
                $parsed = FactValueParser::parse($value);
                if ($fact->exists && (FactValueParser::toJsonNumber($fact->number) !== $parsed['number']
                    || (string) $fact->prefix !== $parsed['prefix'] || (string) $fact->suffix !== $parsed['suffix'])) {
                    $fact->number = $parsed['number'];
                }

                // The reviewed registry is the verification of a seeded fact.
                if ($status === ContentStatus::PUBLISHED && $fact->exists && $fact->getOriginal('status') === ContentStatus::UNVERIFIED) {
                    $fact->markVerified(null);
                }

                $report->record($this->persist($fact));
            });
        }

        return $report;
    }

    /** Source-title rules shared with the frontend (content/sources.yaml); optional. */
    private function sourceMeta(string $file, ImportReport $report): FactSourceMeta
    {
        if (! is_file($file)) {
            return FactSourceMeta::none();
        }

        return FactSourceMeta::fromRows($this->parse($file, $report));
    }

    /**
     * `value` is the verbatim printed value (English); `value_l10n: {ru, uz}` in the
     * registry carries translations of descriptive values ("up to 15%" → "до 15%").
     * A changed English value resets all locales; otherwise a locale is filled from
     * the registry only while it is still an untranslated copy of English, so
     * translations edited in the CMS survive re-imports.
     *
     * @return array{en: string, ru: string, uz: string}
     */
    private function factValue(Fact $fact, string $value, mixed $l10n): array
    {
        $l10n = is_array($l10n) ? $l10n : [];
        $seeded = ['en' => $value];
        foreach (['ru', 'uz'] as $locale) {
            $text = $this->scalarText($l10n[$locale] ?? '');
            $seeded[$locale] = $text !== '' ? $text : $value;
        }

        if (! $fact->exists || LocalizedText::resolve($fact->value, 'en') !== $value) {
            return $seeded;
        }

        $current = is_array($fact->value) ? $fact->value : [];
        $next = ['en' => $value];
        foreach (['ru', 'uz'] as $locale) {
            $stored = is_string($current[$locale] ?? null) ? $current[$locale] : $value;
            $next[$locale] = $stored === $value ? $seeded[$locale] : $stored;
        }

        return $next;
    }

    // ---------------------------------------------------------------- pages

    /** @return list<ImportReport> */
    private function importPages(string $dir): array
    {
        $pages = new ImportReport('pages');
        $sections = new ImportReport('sections');

        if (! is_dir($dir)) {
            $pages->warn("{$dir} not found — pages skipped");

            return [$pages, $sections];
        }

        $files = glob($dir.'/*.yaml') ?: [];
        sort($files);

        foreach ($files as $file) {
            $data = $this->readMap($file, $pages);
            if ($data === null) {
                continue;
            }

            $slug = $data['slug'] ?? pathinfo($file, PATHINFO_FILENAME);
            if (! is_string($slug) || preg_match('/^[a-z0-9-]{1,80}$/', $slug) !== 1) {
                $pages->warn(basename($file).': invalid slug — skipped');
                $pages->record('skipped');

                continue;
            }

            $this->guard($pages, "page {$slug}", function () use ($data, $slug, $pages, $sections): void {
                $page = Page::query()->where('slug', $slug)->first() ?? new Page(['slug' => $slug]);
                $this->assign($page, [
                    'title' => LocalizedText::normalize($data['title'] ?? $slug),
                    'seo_title' => LocalizedText::normalize($data['seo_title'] ?? null),
                    'seo_description' => LocalizedText::normalize($data['seo_description'] ?? null),
                    'og_image_key' => $this->nullableText($data['og_image_key'] ?? null),
                    'status' => $this->status($data['status'] ?? ContentStatus::PUBLISHED),
                ]);
                $pages->record($this->persist($page));

                $this->importSections($page, is_array($data['sections'] ?? null) ? $data['sections'] : [], $sections);
            });
        }

        return [$pages, $sections];
    }

    /** @param  array<int, mixed>  $rows */
    private function importSections(Page $page, array $rows, ImportReport $report): void
    {
        $seen = [];

        foreach (array_values($rows) as $i => $row) {
            $key = is_array($row) ? ($row['key'] ?? null) : null;
            $type = is_array($row) ? ($row['type'] ?? null) : null;

            if (! is_string($key) || $key === '' || ! is_string($type) || ! array_key_exists($type, Section::TYPES)) {
                $report->warn("page {$page->slug} section #{$i}: missing key or unknown type — skipped");
                $report->record('skipped');

                continue;
            }

            if (isset($seen[$key])) {
                $report->warn("page {$page->slug}: duplicate section key {$key} — skipped");
                $report->record('skipped');

                continue;
            }
            $seen[$key] = true;

            $sceneProblem = $type === 'scene' ? Section::sceneProblem(is_array($row['data'] ?? null) ? $row['data'] : []) : null;
            if ($sceneProblem !== null) {
                $report->warn("page {$page->slug} section {$key}: {$sceneProblem} — skipped");
                $report->record('skipped');

                continue;
            }

            if (! array_key_exists('status', $row)) {
                $report->warn("page {$page->slug} section {$key}: no status — imported as draft");
            }

            $this->guard($report, "section {$page->slug}/{$key}", function () use ($page, $row, $key, $type, $i, $report): void {
                $section = Section::query()->where('page_id', $page->id)->where('key', $key)->first()
                    ?? new Section(['page_id' => $page->id, 'key' => $key]);

                $this->assign($section, [
                    'type' => $type,
                    'sort' => isset($row['sort']) && is_numeric($row['sort']) ? (int) $row['sort'] : ($i + 1) * 10,
                    'eyebrow' => $this->optionalMap($row['eyebrow'] ?? null),
                    'title' => $this->optionalMap($row['title'] ?? null),
                    'body' => $this->optionalMap($row['body'] ?? null),
                    'data' => is_array($row['data'] ?? null) ? $row['data'] : [],
                    'status' => $this->status($row['status'] ?? ContentStatus::DRAFT),
                ]);
                $section->setRelation('page', $page);

                $report->record($this->persist($section));
            });
        }

        // Sections the YAML no longer has are left alone (they may be CMS-only),
        // but a published one is reported: it most likely needs retiring.
        $stale = Section::query()->where('page_id', $page->id)
            ->whereNotIn('key', array_keys($seen))
            ->where('status', ContentStatus::PUBLISHED)
            ->pluck('key');
        foreach ($stale as $key) {
            $report->warn("page {$page->slug}: published section {$key} is not in pages/{$page->slug}.yaml — unpublish or delete it if it was retired");
        }
    }

    // ---------------------------------------------------------------- faq

    private function importFaq(string $file): ImportReport
    {
        $report = new ImportReport('faq');

        foreach ($this->readList($file, $report) as $i => $row) {
            $key = is_array($row) ? ($row['key'] ?? null) : null;
            if (! is_string($key) || $key === '' || ! isset($row['question'], $row['answer'])) {
                $report->warn("faq.yaml #{$i}: missing key, question or answer — skipped");
                $report->record('skipped');

                continue;
            }

            $this->guard($report, "faq {$key}", function () use ($row, $key, $i, $report): void {
                $faq = Faq::query()->where('key', $key)->first() ?? new Faq(['key' => $key]);
                $this->assign($faq, [
                    'category' => $this->nullableText($row['category'] ?? null),
                    'sort' => isset($row['sort']) && is_numeric($row['sort']) ? (int) $row['sort'] : ($i + 1) * 10,
                    'question' => LocalizedText::normalize($row['question']),
                    'answer' => LocalizedText::normalize($row['answer']),
                    'status' => $this->status($row['status'] ?? ContentStatus::PUBLISHED),
                ]);
                $report->record($this->persist($faq));
            });
        }

        return $report;
    }

    // ---------------------------------------------------------------- images

    private function importImages(string $file): ImportReport
    {
        $report = new ImportReport('images');

        foreach ($this->readList($file, $report) as $i => $row) {
            $key = is_array($row) ? ($row['key'] ?? null) : null;
            $path = is_array($row) ? ($row['file'] ?? $key) : null;
            if (! is_string($key) || $key === '' || ! is_string($path) || $path === '') {
                $report->warn("images.yaml #{$i}: missing key or file — skipped");
                $report->record('skipped');

                continue;
            }

            $this->guard($report, "image {$key}", function () use ($row, $key, $path, $i, $report): void {
                $asset = MediaAsset::query()->where('key', $key)->first() ?? new MediaAsset(['key' => $key]);
                $this->assign($asset, [
                    'disk' => MediaAsset::DISK_STATIC,
                    'path' => $path,
                    'width' => isset($row['width']) ? (int) $row['width'] : null,
                    'height' => isset($row['height']) ? (int) $row['height'] : null,
                    'alt' => LocalizedText::normalize($row['alt'] ?? null),
                    'author' => $this->nullableText($row['author'] ?? null),
                    'license' => $this->nullableText($row['license'] ?? null),
                    'license_url' => $this->nullableText($row['license_url'] ?? null),
                    'source_url' => $this->nullableText($row['source_url'] ?? null),
                    'commons_title' => $this->nullableText($row['commons_title'] ?? null),
                    'modifications' => $this->nullableText($row['modifications'] ?? null),
                    'attribution' => $this->nullableText($row['attribution'] ?? null),
                    'place' => $this->nullableText($row['place'] ?? null),
                    'focal' => is_array($row['focal'] ?? null) ? array_values($row['focal']) : null,
                    'status' => $this->status($row['status'] ?? ContentStatus::PUBLISHED),
                    'sort' => ($i + 1) * 10,
                ]);
                $report->record($this->persist($asset));
            });
        }

        return $report;
    }

    // ---------------------------------------------------------------- helpers

    /** Set only attributes whose value really differs (jsonb key order ignored). */
    private function assign(Model $model, array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            if (! $model->exists || ! Canonical::same($model->getAttribute($key), $value)) {
                $model->setAttribute($key, $value);
            }
        }
    }

    private function persist(Model $model): string
    {
        if ($model->exists && ! $model->isDirty()) {
            return 'unchanged';
        }

        $created = ! $model->exists;
        $model->save();

        return $created ? 'created' : 'updated';
    }

    /** Run one row in a savepoint: a failing row is skipped, not fatal. */
    private function guard(ImportReport $report, string $label, \Closure $callback): void
    {
        try {
            DB::connection('it')->transaction($callback);
        } catch (ValidationException $e) {
            $report->warn("{$label}: ".implode(' ', $e->validator->errors()->all()).' — skipped');
            $report->record('skipped');
        } catch (QueryException $e) {
            $report->warn("{$label}: database error ({$e->getCode()}) — skipped");
            $report->record('skipped');
        }
    }

    /** @return list<mixed> */
    private function readList(string $file, ImportReport $report): array
    {
        $data = $this->parse($file, $report);
        if ($data === null) {
            return [];
        }

        if (! is_array($data) || ! array_is_list($data)) {
            $report->warn(basename($file).': expected a YAML list — skipped');

            return [];
        }

        return $data;
    }

    /** @return array<string, mixed>|null */
    private function readMap(string $file, ImportReport $report): ?array
    {
        $data = $this->parse($file, $report);
        if ($data === null) {
            return null;
        }

        if (! is_array($data) || array_is_list($data)) {
            $report->warn(basename($file).': expected a YAML mapping — skipped');
            $report->record('skipped');

            return null;
        }

        return $data;
    }

    private function parse(string $file, ImportReport $report): mixed
    {
        if (! is_file($file)) {
            $report->warn("{$file} not found — skipped");

            return null;
        }

        try {
            return Yaml::parseFile($file);
        } catch (ParseException $e) {
            $report->warn(basename($file).': YAML error: '.$e->getMessage());

            return null;
        }
    }

    private function status(mixed $value): string
    {
        return is_string($value) && in_array($value, ContentStatus::ALL, true) ? $value : ContentStatus::DRAFT;
    }

    /** @return array<string, ?string>|null */
    private function optionalMap(mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        return LocalizedText::normalize($value);
    }

    private function scalarText(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function nullableText(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
