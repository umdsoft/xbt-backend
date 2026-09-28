<?php

declare(strict_types=1);

namespace App\Domains\It\Console\Commands;

use App\Domains\It\Services\Import\ContentImporter;
use Illuminate\Console\Command;

/**
 * Imports the content repo into the CMS (idempotent upsert, see ContentImporter).
 *
 *   php artisan it:seed-content --path=D:/kadr/it-digital-xorazm/content
 *   php artisan it:seed-content --path=... --only=facts,faq --dry-run
 */
final class SeedContentCommand extends Command
{
    protected $signature = 'it:seed-content
        {--path= : Content directory (contains facts.yaml, pages/, faq.yaml, images.yaml)}
        {--only= : Comma-separated subset: facts,pages,faq,images}
        {--dry-run : Report what would change, write nothing}';

    protected $description = 'Import IT portal content (facts, pages, FAQ, images) from YAML into the CMS';

    public function handle(ContentImporter $importer): int
    {
        $path = (string) $this->option('path');
        if ($path === '' || ! is_dir($path)) {
            $this->error('--path must point to the content directory.');

            return self::FAILURE;
        }

        $only = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('only')))));
        $unknown = array_diff($only, ContentImporter::PARTS);
        if ($unknown !== []) {
            $this->error('Unknown --only part(s): '.implode(', ', $unknown).'. Allowed: '.implode(', ', ContentImporter::PARTS));

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $reports = $importer->run($path, $only, $dryRun);

        foreach ($reports as $report) {
            foreach ($report->warnings as $warning) {
                $this->warn("[{$report->name}] {$warning}");
            }
        }

        $this->table(
            ['part', 'created', 'updated', 'unchanged', 'skipped'],
            array_map(static fn ($r): array => array_values($r->toArray()), $reports),
        );

        $this->info($dryRun ? 'Dry run: nothing was written.' : 'Import finished.');

        return self::SUCCESS;
    }
}
