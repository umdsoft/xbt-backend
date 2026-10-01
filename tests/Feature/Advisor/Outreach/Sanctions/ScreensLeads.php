<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Sanctions;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\Pipeline\SanctionsStep;
use App\Domains\Advisor\Outreach\Services\Sanctions\SanctionsDataset;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;

/**
 * Leads ready for the sanctions step and a run of it, for tests built on OutreachTestCase with SanctionsFixtures.
 * Expects $this->now (the test's frozen time).
 */
trait ScreensLeads
{
    /** @param  list<array<string, mixed>>|null  $rows  default: sanctionedRows() */
    protected function installDataset(?array $rows = null, string $version = self::VERSION, string $updatedAt = self::UPDATED_AT, ?Carbon $at = null): void
    {
        $this->fakeOpenSanctions($this->sanctionsCsv($rows ?? $this->sanctionedRows()), $version, $updatedAt);
        $this->assertSame('updated', app(SanctionsDataset::class)->refresh($at ?? $this->now)['outcome']);
    }

    /** @param  array<string, mixed>  $attrs */
    protected function lead(string $name, array $attrs = [], ?string $brand = null): Company
    {
        $lead = $this->company($this->viloyat(), array_merge([
            'name' => $name, 'stage' => Stage::VERIFIED, 'tier' => 'B', 'domain' => 'lead-'.uniqid().'.test',
        ], $attrs));
        $lead->forceFill(['facts' => [
            'status' => 'ok', 'brand_name' => $brand ?? '', 'domain' => $lead->domain, 'what_they_do' => 'Software.',
            'facts' => [], 'source_url' => null, 'fetched_at' => $this->now->toIso8601String(), 'model' => null,
        ]])->save();
        $this->contact($lead);

        return $lead->fresh();
    }

    /** @return array<string, mixed> */
    protected function screen(int $batch = 500): array
    {
        return app(SanctionsStep::class)->run($batch, Carbon::now());
    }
}
