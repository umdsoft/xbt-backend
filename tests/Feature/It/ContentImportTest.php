<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\It\Models\Fact;
use App\Domains\It\Models\Faq;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Models\Page;
use App\Domains\It\Models\Section;
use App\Domains\It\Services\Import\ContentImporter;
use App\Domains\It\Support\ContentStatus;
use Illuminate\Support\Facades\File;

/**
 * `it:seed-content`: YAML -> CMS upsert by natural keys, idempotent, with
 * created/updated/unchanged counts, dry-run and missing-file tolerance.
 */
final class ContentImportTest extends ItTestCase
{
    private function fixtures(): string
    {
        return base_path('tests/Fixtures/It/content');
    }

    /** @return array<string, array{created: int, updated: int, unchanged: int, skipped: int}> */
    private function import(?string $root = null, array $only = [], bool $dryRun = false): array
    {
        $out = [];
        foreach (app(ContentImporter::class)->run($root ?? $this->fixtures(), $only, $dryRun) as $report) {
            $out[$report->name] = array_slice($report->toArray(), 1);
        }

        return $out;
    }

    public function test_imports_all_parts_and_is_idempotent(): void
    {
        $first = $this->import();

        $this->assertSame(['created' => 3, 'updated' => 0, 'unchanged' => 0, 'skipped' => 1], $first['facts']);
        $this->assertSame(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0], $first['pages']);
        $this->assertSame(['created' => 3, 'updated' => 0, 'unchanged' => 0, 'skipped' => 1], $first['sections']);
        $this->assertSame(['created' => 2, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0], $first['faq']);
        $this->assertSame(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'skipped' => 1], $first['images']);

        $second = $this->import();

        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 3, 'skipped' => 1], $second['facts']);
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 1, 'skipped' => 0], $second['pages']);
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 3, 'skipped' => 1], $second['sections']);
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 2, 'skipped' => 0], $second['faq']);
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 1, 'skipped' => 1], $second['images']);
    }

    public function test_fact_mapping(): void
    {
        $this->import(only: ['facts']);

        $residents = Fact::query()->findOrFail('test_import_residents');
        $this->assertSame(ContentStatus::PUBLISHED, $residents->status, 'verified -> published');
        $this->assertSame(['en' => '98', 'ru' => '98', 'uz' => '98'], $residents->value, 'value copied to every locale');
        $this->assertSame('98.000000', $residents->number);
        $this->assertSame('Резиденты IT Park в Хорезмской области', $residents->label['ru']);
        $this->assertSame('khorezm', $residents->scope);

        $growth = Fact::query()->findOrFail('test_import_growth');
        $this->assertSame('$', $growth->prefix);
        $this->assertSame('B', $growth->suffix);
        $this->assertSame('Tashkent', $growth->region);
        $this->assertNull($growth->label['ru']);

        $unverified = Fact::query()->findOrFail('test_import_unverified');
        $this->assertSame(ContentStatus::UNVERIFIED, $unverified->status);
        $this->assertNull($unverified->number, '12-floor is not a clean number');
    }

    public function test_cms_translation_of_unchanged_value_survives_reimport(): void
    {
        $this->import(only: ['facts']);
        $fact = Fact::query()->findOrFail('test_import_residents');
        $fact->value = ['en' => '98', 'ru' => '98 компаний', 'uz' => '98 ta kompaniya'];
        $fact->save();

        $report = $this->import(only: ['facts']);

        $this->assertSame(3, $report['facts']['unchanged']);
        $this->assertSame('98 компаний', $fact->refresh()->value['ru']);
    }

    public function test_value_l10n_translates_descriptive_values_without_clobbering_cms_edits(): void
    {
        $root = storage_path('framework/testing/it-import-l10n');
        File::ensureDirectoryExists($root);
        $yaml = static fn (string $ru): string => <<<YAML
            - id: test_import_l10n
              value: "up to 15%"
              value_l10n: { ru: "{$ru}", uz: "15% gacha" }
              label: { en: "Salary compensation", ru: "Компенсация зарплаты", uz: "Ish haqi kompensatsiyasi" }
              source: "fixture"
              status: verified
            YAML;

        try {
            File::put("{$root}/facts.yaml", $yaml('до 15%'));
            $this->import($root, ['facts']);
            $fact = Fact::query()->findOrFail('test_import_l10n');
            $this->assertSame(['en' => 'up to 15%', 'ru' => 'до 15%', 'uz' => '15% gacha'], $fact->value);

            // A CMS edit survives a re-import that carries a different registry translation.
            $fact->value = ['en' => 'up to 15%', 'ru' => 'не более 15%', 'uz' => '15% gacha'];
            $fact->save();
            File::put("{$root}/facts.yaml", $yaml('до 15 %'));
            $this->import($root, ['facts']);
            $this->assertSame('не более 15%', $fact->refresh()->value['ru']);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_untranslated_copy_is_filled_from_value_l10n_on_reimport(): void
    {
        $root = storage_path('framework/testing/it-import-l10n-fill');
        File::ensureDirectoryExists($root);

        try {
            File::put("{$root}/facts.yaml", "- id: test_import_fill\n  value: \"NO\"\n  source: fixture\n  status: verified\n");
            $this->import($root, ['facts']);
            $this->assertSame('NO', Fact::query()->findOrFail('test_import_fill')->value['ru']);

            File::put("{$root}/facts.yaml", "- id: test_import_fill\n  value: \"NO\"\n  value_l10n: { ru: \"Нет\", uz: \"Yoʻq\" }\n  source: fixture\n  status: verified\n");
            $this->import($root, ['facts']);
            $this->assertSame(['en' => 'NO', 'ru' => 'Нет', 'uz' => 'Yoʻq'], Fact::query()->findOrFail('test_import_fill')->value);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_source_title_and_url_are_derived_from_shared_sources_list(): void
    {
        $root = storage_path('framework/testing/it-import-sources');
        File::ensureDirectoryExists($root);

        try {
            File::put("{$root}/sources.yaml", <<<'YAML'
                - match: 'my\.it-park\.uz'
                  title: IT Park — my
                - match: 'it-park\.uz'
                  title: IT Park site
                - match: 'Regions of Uzbekistan\.pdf'
                  title: Regions PDF
                YAML);
            File::put("{$root}/facts.yaml", implode(PHP_EOL, [
                '- id: test_src_web',
                '  value: "One Stop Shop"',
                '  source: "https://my.it-park.uz/en/services"',
                '  status: verified',
                '- id: test_src_pdf',
                '  value: "98"',
                '  source: "docs/it-park/Regions of Uzbekistan.pdf, p. 2"',
                '  status: verified',
                '- id: test_src_explicit',
                '  value: "1"',
                '  source: "https://it-park.uz/x"',
                '  source_title: "Explicit"',
                '  status: verified',
            ]).PHP_EOL);

            $this->import($root, ['facts']);

            $web = Fact::query()->findOrFail('test_src_web');
            $this->assertSame('IT Park — my', $web->source_title, 'specific rule wins over the general one');
            $this->assertSame('https://my.it-park.uz/en/services', $web->source_url);

            $pdf = Fact::query()->findOrFail('test_src_pdf');
            $this->assertSame('Regions PDF', $pdf->source_title);
            $this->assertNull($pdf->source_url);

            $this->assertSame('Explicit', Fact::query()->findOrFail('test_src_explicit')->source_title);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_verified_in_yaml_publishes_a_previously_unverified_fact(): void
    {
        $this->import(only: ['facts']);
        Fact::query()->whereKey('test_import_residents')->update(['status' => ContentStatus::UNVERIFIED]);

        $report = $this->import(only: ['facts']);

        $this->assertSame(1, $report['facts']['updated']);
        $fact = Fact::query()->findOrFail('test_import_residents');
        $this->assertSame(ContentStatus::PUBLISHED, $fact->status);
        $this->assertNotNull($fact->verified_at);
    }

    public function test_page_and_sections_mapping(): void
    {
        $this->import();

        $page = Page::query()->where('slug', 'test-fixture-page')->firstOrFail();
        $this->assertSame(ContentStatus::PUBLISHED, $page->status);
        $this->assertSame('test-fixture-image', $page->og_image_key);
        $this->assertSame(['en' => 'Fixture page description', 'ru' => null, 'uz' => null], $page->seo_description);

        $sections = Section::query()->where('page_id', $page->id)->orderBy('sort')->get()->keyBy('key');
        $this->assertSame(['hero', 'numbers', 'later'], $sections->keys()->all());
        $this->assertSame(10, $sections['hero']->sort);
        $this->assertSame(['image_key' => 'test-fixture-image'], $sections['hero']->data);
        $this->assertSame('test_import_growth', $sections['numbers']->data['items'][1]['fact']);
        $this->assertSame(ContentStatus::DRAFT, $sections['later']->status, 'no status -> draft');

        $json = $this->getJson('/api/it/public/pages/test-fixture-page?locale=ru')->assertOk()->json();
        $this->assertSame(['hero', 'numbers'], array_column($json['sections'], 'key'));
        $this->assertSame(['test_import_residents', 'test_import_growth'], array_column($json['sections'][1]['facts'], 'key'));
    }

    public function test_faq_and_images_mapping(): void
    {
        $this->import(only: ['faq', 'images']);

        $faq = Faq::query()->where('key', 'test-residency-who')->firstOrFail();
        $this->assertSame('it-park', $faq->category);
        $this->assertSame('Kim rezident boʻla oladi?', $faq->question['uz']);
        $this->assertSame(ContentStatus::PUBLISHED, $faq->status);

        $image = MediaAsset::query()->where('key', 'test-fixture-image')->firstOrFail();
        $this->assertSame(MediaAsset::DISK_STATIC, $image->disk);
        $this->assertSame('test-fixture-image', $image->path);
        $this->assertSame(1920, $image->width);
        $this->assertSame([0.5, 0.4], $image->focal);
        $this->assertFalse(MediaAsset::query()->where('key', 'test-fixture-unlicensed')->exists(), 'licence data is mandatory');
    }

    public function test_changed_yaml_updates_rows(): void
    {
        $dir = storage_path('framework/testing/it-content-'.uniqid());
        File::copyDirectory($this->fixtures(), $dir);

        try {
            $this->import($dir);
            File::put($dir.'/faq.yaml', str_replace('Companies in the IT sector.', 'IT companies of any size.', File::get($dir.'/faq.yaml')));

            $report = $this->import($dir, ['faq']);

            $this->assertSame(['created' => 0, 'updated' => 1, 'unchanged' => 1, 'skipped' => 0], $report['faq']);
            $this->assertSame('IT companies of any size.', Faq::query()->where('key', 'test-residency-who')->value('answer')['en']);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_scene_sections_need_a_known_scene_and_retired_sections_are_reported(): void
    {
        $dir = storage_path('framework/testing/it-scenes-'.uniqid());
        File::copyDirectory($this->fixtures(), $dir);
        $page = $dir.'/pages/test-fixture-page.yaml';

        try {
            File::append($page, <<<'YAML'
              - key: portrait
                type: scene
                title: { en: "Portrait" }
                data: { scene: portrait, alt: { en: "A portrait in digits" } }
                status: published
              - key: ecosystem
                type: scene
                title: { en: "Old constellation" }
                data: { scene: ecosystem }
                status: published

            YAML);
            $reports = app(ContentImporter::class)->run($dir, ['pages']);
            $warnings = collect($reports)->flatMap(fn ($r) => $r->warnings)->implode(PHP_EOL);

            $pageId = Page::query()->where('slug', 'test-fixture-page')->value('id');
            $this->assertTrue(Section::query()->where('page_id', $pageId)->where('key', 'portrait')->exists());
            $this->assertFalse(Section::query()->where('page_id', $pageId)->where('key', 'ecosystem')->exists());
            $this->assertStringContainsString('section ecosystem: data.scene must be one of', $warnings);

            // The portrait leaves the YAML: it stays in the CMS, but the import says so.
            File::put($page, preg_replace('/  - key: portrait\R.*?status: published\R/s', '', File::get($page)));
            $reports = app(ContentImporter::class)->run($dir, ['pages']);
            $warnings = collect($reports)->flatMap(fn ($r) => $r->warnings)->implode(PHP_EOL);
            $this->assertStringContainsString('published section portrait is not in pages/test-fixture-page.yaml', $warnings);
            $this->assertTrue(Section::query()->where('page_id', $pageId)->where('key', 'portrait')->exists(), 'never deleted by the import');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_dry_run_writes_nothing(): void
    {
        $report = $this->import(dryRun: true);

        $this->assertSame(3, $report['facts']['created']);
        $this->assertFalse(Fact::query()->whereKey('test_import_residents')->exists());
        $this->assertFalse(Page::query()->where('slug', 'test-fixture-page')->exists());
    }

    public function test_missing_files_are_skipped_with_warnings(): void
    {
        $dir = storage_path('framework/testing/it-empty-'.uniqid());
        File::ensureDirectoryExists($dir);

        try {
            $reports = app(ContentImporter::class)->run($dir);
            $warnings = collect($reports)->flatMap(fn ($r) => $r->warnings)->implode("\n");

            $this->assertStringContainsString('facts.yaml not found', $warnings);
            $this->assertStringContainsString('faq.yaml not found', $warnings);
            $this->assertStringContainsString('images.yaml not found', $warnings);
            $this->assertStringContainsString('pages', $warnings);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_artisan_command(): void
    {
        $this->artisan('it:seed-content', ['--path' => $this->fixtures(), '--only' => 'facts,faq', '--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->artisan('it:seed-content', ['--path' => $this->fixtures(), '--only' => 'nope'])->assertFailed();
        $this->artisan('it:seed-content', ['--path' => base_path('does-not-exist')])->assertFailed();
    }
}
