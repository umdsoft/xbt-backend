<?php

declare(strict_types=1);

namespace App\Domains\It\Database\Seeders;

use App\Domains\It\Models\Company;
use App\Domains\It\Models\EducationCenter;
use App\Domains\It\Models\Event;
use App\Domains\It\Models\NewsPost;
use App\Domains\It\Models\Partner;
use App\Domains\It\Models\Project;
use App\Domains\It\Models\Resident;
use App\Domains\It\Models\Startup;
use App\Domains\It\Services\ContentChangeNotifier;
use App\Domains\It\Support\ContentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * LOCAL ONLY: fake catalogue rows so the frontend has something to render.
 * Every slug and name starts with `demo_`; the models refuse such rows in
 * production (RefusesDemoRowsInProduction) and this seeder refuses to run
 * anywhere but APP_ENV=local. Idempotent (updateOrCreate by slug).
 */
final class ItDemoCatalogueSeeder extends Seeder
{
    public function run(ContentChangeNotifier $notifier): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('ItDemoCatalogueSeeder runs only with APP_ENV=local.');
        }

        $notifier->quietly(function (): void {
            $this->residents();
            $this->catalogue();
        });
        $notifier->changedEverything();

        $this->command?->info('Demo catalogue (demo_*) seeded.');
    }

    private function residents(): void
    {
        $rows = [
            ['demo_acme_soft', 'Software development', 'Fintech', 25, ['KZ', 'RU', 'TR'], 'Urgench'],
            ['demo_khiva_bpo', 'BPO', 'Customer support', 140, ['DE', 'US'], 'Khiva'],
            ['demo_amu_games', 'Game development', 'Mobile games', 8, ['US'], 'Urgench'],
        ];

        foreach ($rows as $i => [$slug, $sector, $sub, $employees, $markets, $district]) {
            $this->upsert(Resident::class, $slug, [
                'name' => $slug,
                'sector' => $sector,
                'sub_sector' => $sub,
                'employees_count' => $employees,
                'export_markets' => $markets,
                'description' => $this->text('Demo resident company (fake data for local development).'),
                'website' => 'https://example.com',
                'district' => $district,
                'resident_since' => '2024-03',
                'publish_consent' => true,
                'sort' => ($i + 1) * 10,
            ]);
        }
    }

    private function catalogue(): void
    {
        $this->upsert(Partner::class, 'demo_partner_it_park', [
            'name' => $this->text('demo_IT Park partner'),
            'type' => 'it_park',
            'country' => 'UZ',
            'description' => $this->text('Demo partner (fake data).'),
            'publish_consent' => true,
        ]);

        $this->upsert(EducationCenter::class, 'demo_university_faculty', [
            'name' => $this->text('demo_University faculty'),
            'type' => 'university_faculty',
            'district' => 'Urgench',
            'programs' => ['Software engineering', 'Data science'],
            'languages' => ['uz', 'ru', 'en'],
            'graduates_per_year' => 120,
            'graduates_year' => 2025,
            'graduates_source' => 'demo data',
            'publish_consent' => true,
        ]);

        $this->upsert(Startup::class, 'demo_startup_edtech', [
            'name' => 'demo_Edtech startup',
            'stage' => 'seed',
            'sector' => 'Edtech',
            'team_size' => 4,
            'founded_year' => 2025,
            'looking_for' => ['investment', 'partner'],
            'description' => $this->text('Demo startup (fake data).'),
            'publish_consent' => true,
        ]);

        $this->upsert(Company::class, 'demo_company_bpo', [
            'name' => 'demo_BPO company',
            'sector' => 'BPO',
            'employees_count' => 150,
            'description' => $this->text('Demo company (fake data).'),
            'publish_consent' => true,
        ]);

        $this->upsert(Project::class, 'demo_project_data_center', [
            'title' => $this->text('demo_Data centre project'),
            'sector' => 'IT infrastructure',
            'stage' => 'concept',
            'location' => 'Urgench',
            'description' => $this->text('Demo investment project (fake data).'),
            'publish_consent' => true,
        ]);

        $this->upsert(Event::class, 'demo_event_upcoming_forum', [
            'title' => $this->text('demo_Upcoming IT forum'),
            'type' => 'forum',
            'starts_at' => now()->addMonth()->startOfDay()->addHours(9),
            'ends_at' => now()->addMonth()->startOfDay()->addHours(17),
            'city' => 'Urgench',
            'format' => 'hybrid',
            'description' => $this->text('Demo event (fake data).'),
        ]);

        $this->upsert(Event::class, 'demo_event_past_delegation', [
            'title' => $this->text('demo_Past delegation'),
            'type' => 'delegation',
            'starts_at' => now()->subMonth()->startOfDay()->addHours(10),
            'city' => 'Khiva',
            'format' => 'offline',
            'description' => $this->text('Demo event (fake data).'),
        ]);

        $this->upsert(NewsPost::class, 'demo_news_welcome', [
            'title' => $this->text('demo_Welcome to the portal'),
            'excerpt' => $this->text('Demo news excerpt (fake data).'),
            'body' => $this->text("Demo news body.\n\n- fake\n- data"),
            'published_at' => now()->subDay(),
        ]);
    }

    /**
     * @param  class-string<Model>  $class
     * @param  array<string, mixed>  $attributes
     */
    private function upsert(string $class, string $slug, array $attributes): void
    {
        $class::query()->updateOrCreate(['slug' => $slug], $attributes + ['status' => ContentStatus::PUBLISHED]);
    }

    /** @return array<string, string> */
    private function text(string $en): array
    {
        return ['en' => $en, 'ru' => '[ru] '.$en, 'uz' => '[uz] '.$en];
    }
}
