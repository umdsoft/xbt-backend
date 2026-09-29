<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\Advisor\Outreach\Models\Country;
use App\Domains\It\Filament\Resources\Leads\Pages\ViewLead;
use App\Domains\It\Filament\Resources\SitePages\Pages\EditSitePage;
use App\Domains\It\Filament\Resources\SitePages\RelationManagers\SectionsRelationManager;
use App\Domains\It\Models\Company;
use App\Domains\It\Models\EducationCenter;
use App\Domains\It\Models\Event;
use App\Domains\It\Models\Faq;
use App\Domains\It\Models\ItAdminUser;
use App\Domains\It\Models\Lead;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Models\NewsPost;
use App\Domains\It\Models\Partner;
use App\Domains\It\Models\Project;
use App\Domains\It\Models\Resident;
use App\Domains\It\Models\Section;
use App\Domains\It\Models\Startup;
use App\Domains\It\Support\ContentStatus;
use App\Domains\It\Support\IpHasher;
use App\Domains\It\Support\ItAccess;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/** Edit forms render for every resource; the section editor adapts to its type. */
final class CmsFormsTest extends ItTestCase
{
    private ItAdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('it'));

        $this->admin = $this->makeUser(ItAccess::ADMIN);
        $this->admin->saveAppAuthenticationSecret(app(Google2FA::class)->generateSecretKey(16));
        $this->actingAs($this->admin->fresh(), 'it_admin');
    }

    private function base(): string
    {
        return '/'.trim((string) config('it.admin_path'), '/');
    }

    public function test_every_edit_form_renders(): void
    {
        $tag = Str::lower(Str::random(6));
        $media = MediaAsset::query()->forceCreate([
            'key' => 't-m-'.$tag, 'disk' => MediaAsset::DISK_STATIC, 'path' => 'x', 'author' => 'A', 'license' => 'client',
        ]);
        $page = $this->makePage();
        $this->makeSection($page, ['key' => 'numbers', 'type' => 'stats', 'data' => ['items' => [['fact' => 'x']]]]);

        $records = [
            'pages' => $page,
            'facts' => $this->makeFact(),
            'residents' => Resident::query()->create(['slug' => 't-r-'.$tag, 'name' => 'R', 'logo_id' => $media->id]),
            'partners' => Partner::query()->create(['slug' => 't-p-'.$tag, 'name' => ['en' => 'P']]),
            'education' => EducationCenter::query()->create(['slug' => 't-e-'.$tag, 'name' => ['en' => 'E'], 'programs' => ['SE']]),
            'startups' => Startup::query()->create(['slug' => 't-s-'.$tag, 'name' => 'S', 'looking_for' => ['partner']]),
            'companies' => Company::query()->create(['slug' => 't-c-'.$tag, 'name' => 'C']),
            'projects' => Project::query()->create(['slug' => 't-pr-'.$tag, 'title' => ['en' => 'Pr']]),
            'events' => Event::query()->create(['slug' => 't-ev-'.$tag, 'title' => ['en' => 'Ev'], 'starts_at' => now(), 'gallery' => [$media->id]]),
            'news' => NewsPost::query()->create(['slug' => 't-n-'.$tag, 'title' => ['en' => 'N']]),
            'faqs' => Faq::query()->create(['key' => 't-f-'.$tag, 'question' => ['en' => 'Q'], 'answer' => ['en' => 'A']]),
            'media' => $media,
        ];

        foreach ($records as $slug => $record) {
            $this->get($this->base().'/'.$slug.'/'.$record->getRouteKey().'/edit')->assertOk();
        }

        $this->get($this->base().'/pages/'.$page->id)->assertOk();
    }

    public function test_stats_section_is_created_with_structured_data(): void
    {
        $page = $this->makePage();
        $fact = $this->makeFact();

        Livewire::test(SectionsRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditSitePage::class])
            ->callAction(TestAction::make('create')->table(), data: [
                'key' => 'numbers',
                'type' => 'stats',
                'sort' => 20,
                'status' => ContentStatus::PUBLISHED,
                'title' => ['en' => 'Numbers', 'ru' => 'Цифры', 'uz' => 'Raqamlar'],
                'data' => ['items' => [
                    ['fact' => $fact->id, 'caption' => ['en' => 'Companies', 'ru' => 'Компании', 'uz' => null]],
                ]],
            ])
            ->assertHasNoFormErrors();

        $section = Section::query()->where('page_id', $page->id)->where('key', 'numbers')->firstOrFail();
        $this->assertSame('stats', $section->type);
        $this->assertSame($fact->id, $section->data['items'][0]['fact']);
        $this->assertSame('Компании', $section->data['items'][0]['caption']['ru']);
        $this->assertSame(['uz'], $section->missingTranslations());
    }

    public function test_comparison_section_is_edited_as_json(): void
    {
        $page = $this->makePage();

        Livewire::test(SectionsRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditSitePage::class])
            ->callAction(TestAction::make('create')->table(), data: [
                'key' => 'comparison',
                'type' => 'comparison',
                'sort' => 40,
                'status' => ContentStatus::DRAFT,
                'data_json' => '{"columns":[{"en":"Khorezm"}],"rows":[]}',
            ])
            ->assertHasNoFormErrors();

        $section = Section::query()->where('page_id', $page->id)->where('key', 'comparison')->firstOrFail();
        $this->assertSame([['en' => 'Khorezm']], $section->data['columns']);

        Livewire::test(SectionsRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditSitePage::class])
            ->callAction(TestAction::make('create')->table(), data: [
                'key' => 'broken', 'type' => 'comparison', 'sort' => 50, 'status' => ContentStatus::DRAFT,
                'data_json' => '{not json',
            ])
            ->assertHasFormErrors(['data_json']);
    }

    public function test_scene_section_needs_a_scene_the_portal_renders(): void
    {
        $page = $this->makePage();
        $create = fn (string $key, string $json) => Livewire::test(SectionsRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditSitePage::class])
            ->callAction(TestAction::make('create')->table(), data: [
                'key' => $key, 'type' => 'scene', 'sort' => 50, 'status' => ContentStatus::DRAFT, 'data_json' => $json,
            ]);

        $create('portrait', '{"scene":"portrait","alt":{"en":"A portrait in digits"}}')->assertHasNoFormErrors();
        $this->assertSame('portrait', Section::query()->where('page_id', $page->id)->where('key', 'portrait')->value('data')['scene']);

        // The constellation scene was retired; a typo or a missing scene would render nothing.
        $create('ecosystem', '{"scene":"ecosystem"}')->assertHasFormErrors(['data_json']);
        $create('noscene', '{}')->assertHasFormErrors(['data_json']);
    }

    public function test_editing_a_seeded_scene_section_keeps_its_nested_data(): void
    {
        $page = $this->makePage();
        $data = [
            'scene' => 'globe',
            'markets' => [['code' => 'DE', 'lat' => 52.5, 'lon' => 13.4, 'label' => ['en' => 'Germany'], 'fact' => 'x']],
            'ctas' => [['label' => ['en' => 'Go'], 'href' => '/it-park', 'variant' => 'primary']],
            'sources' => [['fact' => 'y']],
        ];
        $section = $this->makeSection($page, ['key' => 'globe', 'type' => 'scene', 'data' => $data]);

        Livewire::test(SectionsRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditSitePage::class])
            ->callAction(TestAction::make('edit')->table($section), data: ['title' => ['en' => 'New title']])
            ->assertHasNoFormErrors();

        $section->refresh();
        $this->assertSame('New title', $section->title['en']);
        $this->assertEquals($data, $section->data, 'JSON-edited scene data round-trips unchanged');
    }

    public function test_editing_a_structured_section_keeps_keys_the_form_does_not_show(): void
    {
        $page = $this->makePage();
        $fact = $this->makeFact();
        $section = $this->makeSection($page, ['key' => 'numbers', 'type' => 'stats', 'data' => [
            'items' => [['fact' => $fact->id, 'caption' => ['en' => 'Old', 'ru' => null, 'uz' => null]]],
            'sources' => [['fact' => $fact->id]],
            'layout' => 'wide',
        ]]);

        Livewire::test(SectionsRelationManager::class, ['ownerRecord' => $page, 'pageClass' => EditSitePage::class])
            ->callAction(TestAction::make('edit')->table($section), data: [
                'data' => ['items' => [['fact' => $fact->id, 'caption' => ['en' => 'New', 'ru' => null, 'uz' => null]]]],
            ])
            ->assertHasNoFormErrors();

        $section->refresh();
        $this->assertSame('New', $section->data['items'][0]['caption']['en']);
        $this->assertSame([['fact' => $fact->id]], $section->data['sources']);
        $this->assertSame('wide', $section->data['layout']);
    }

    public function test_forward_to_crm_action_is_hidden_when_flag_is_off(): void
    {
        $lead = Lead::query()->create([
            'company' => 'Acme', 'country' => 'XA', 'sector' => 'software', 'team_size' => '1-10',
            'interest' => 'invest', 'name' => 'N', 'email' => 'n@acme-'.Str::lower(Str::random(6)).'.test', 'locale' => 'en',
            'consent_at' => now(), 'ip_hash' => IpHasher::hash('1.1.1.1'),
        ]);

        config(['it.crm.forward_leads' => false]);
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->assertActionHidden('forwardToCrm');

        config(['it.crm.forward_leads' => true]);
        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->assertActionVisible('forwardToCrm');
    }

    public function test_forward_to_crm_action_records_rejection(): void
    {
        Country::query()->updateOrCreate(['code' => 'XA'], ['name' => 'Test XA', 'excluded' => false]);
        config(['it.crm.forward_leads' => true, 'it.crm.owner_login' => null]);
        $lead = Lead::query()->create([
            'company' => 'Acme', 'country' => 'XA', 'sector' => 'software', 'team_size' => '1-10',
            'interest' => 'invest', 'name' => 'N', 'email' => 'n@acme-'.Str::lower(Str::random(6)).'.test', 'locale' => 'en',
            'consent_at' => now(), 'ip_hash' => IpHasher::hash('1.1.1.1'),
        ]);

        Livewire::test(ViewLead::class, ['record' => $lead->getRouteKey()])->callAction('forwardToCrm');

        $this->assertStringStartsWith('crm_owner_not_configured', (string) $lead->refresh()->crm_last_error);
        $this->assertNull($lead->crm_forwarded_at);
    }
}
