<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\It\Filament\Auth\Login;
use App\Domains\It\Filament\Pages\Settings;
use App\Domains\It\Filament\Resources\Facts\Pages\EditFact;
use App\Domains\It\Filament\Resources\Leads\Pages\EditLead;
use App\Domains\It\Filament\Resources\SitePages\Pages\CreateSitePage;
use App\Domains\It\Models\Fact;
use App\Domains\It\Models\ItAdminUser;
use App\Domains\It\Models\Lead;
use App\Domains\It\Models\Page;
use App\Domains\It\Models\Setting;
use App\Domains\It\Support\ContentStatus;
use App\Domains\It\Support\IpHasher;
use App\Domains\It\Support\ItAccess;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/**
 * Filament panel `it`: own guard, `login` field, required TOTP, role gates
 * (no it role -> no panel; viewer -> no incoming requests/PII; editor -> no
 * settings/audit; admin -> everything).
 */
final class CmsAccessTest extends ItTestCase
{
    private const PASSWORD = 'secret-password-123';

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('it'));
    }

    private function base(): string
    {
        return '/'.trim((string) config('it.admin_path'), '/');
    }

    /** CMS user that already enrolled TOTP (so the MFA-required gate passes). */
    private function enrolled(string $role): ItAdminUser
    {
        $user = $this->makeUser($role);
        $user->saveAppAuthenticationSecret(app(Google2FA::class)->generateSecretKey(16));

        return $user->fresh();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get($this->base())->assertRedirect($this->base().'/login');
        $this->get($this->base().'/login')->assertOk()->assertSee('data.login', false);
    }

    public function test_login_with_login_field_then_mfa_enrolment_is_required(): void
    {
        $user = $this->makeUser(ItAccess::EDITOR, password: self::PASSWORD);

        Livewire::test(Login::class)
            ->set('data.login', $user->login)
            ->set('data.password', self::PASSWORD)
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($user, 'it_admin');
        $this->assertGuest('web');

        $this->get($this->base())->assertRedirect(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
    }

    public function test_wrong_password_fails(): void
    {
        $user = $this->makeUser(ItAccess::ADMIN, password: self::PASSWORD);

        Livewire::test(Login::class)
            ->set('data.login', $user->login)
            ->set('data.password', 'wrong-password')
            ->call('authenticate')
            ->assertHasErrors(['data.login']);

        $this->assertGuest('it_admin');
    }

    public function test_account_without_it_role_cannot_sign_in(): void
    {
        $outsider = $this->makeUser(null, password: self::PASSWORD);
        $inactive = $this->makeUser(ItAccess::ADMIN, active: false, password: self::PASSWORD);

        foreach ([$outsider, $inactive] as $user) {
            Livewire::test(Login::class)
                ->set('data.login', $user->login)
                ->set('data.password', self::PASSWORD)
                ->call('authenticate')
                ->assertHasErrors(['data.login']);
        }

        $this->assertGuest('it_admin');
        $this->assertFalse($outsider->canAccessPanel(Filament::getPanel('it')));
    }

    public function test_enrolled_user_must_pass_the_totp_challenge(): void
    {
        $user = $this->enrolled(ItAccess::EDITOR);
        $user->forceFill(['password' => self::PASSWORD])->save();
        $secret = $user->getAppAuthenticationSecret();

        $component = Livewire::test(Login::class)
            ->set('data.login', $user->login)
            ->set('data.password', self::PASSWORD)
            ->call('authenticate');

        $this->assertGuest('it_admin');

        $component->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors();
        $this->assertGuest('it_admin');

        $component->set('data.multiFactor.app.code', app(Google2FA::class)->getCurrentOtp($secret))
            ->call('authenticate')
            ->assertHasNoErrors();
        $this->assertAuthenticatedAs($user, 'it_admin');
    }

    public function test_viewer_reads_content_but_not_incoming_requests(): void
    {
        $viewer = $this->enrolled(ItAccess::VIEWER);
        $this->actingAs($viewer, 'it_admin');

        $this->get($this->base().'/pages')->assertOk();
        $this->get($this->base().'/facts')->assertOk();
        $this->get($this->base().'/pages/create')->assertForbidden();
        $this->get($this->base().'/incoming-requests')->assertForbidden();
        $this->get($this->base().'/settings')->assertForbidden();
        $this->get($this->base().'/audit-log')->assertForbidden();
    }

    public function test_editor_manages_content_and_requests_but_not_settings(): void
    {
        $editor = $this->enrolled(ItAccess::EDITOR);
        $this->actingAs($editor, 'it_admin');

        $this->get($this->base())->assertOk();
        $this->get($this->base().'/pages/create')->assertOk();
        $this->get($this->base().'/incoming-requests')->assertOk();
        $this->get($this->base().'/settings')->assertForbidden();
        $this->get($this->base().'/audit-log')->assertForbidden();
    }

    public function test_admin_reaches_settings_and_audit(): void
    {
        $admin = $this->enrolled(ItAccess::ADMIN);
        $this->actingAs($admin, 'it_admin');

        foreach (['', '/pages', '/facts', '/residents', '/partners', '/education', '/startups', '/companies',
            '/projects', '/events', '/news', '/faqs', '/media', '/incoming-requests', '/settings', '/audit-log', '/profile'] as $path) {
            $this->get($this->base().$path)->assertOk();
        }
    }

    public function test_sso_web_session_does_not_open_the_cms(): void
    {
        $user = $this->enrolled(ItAccess::ADMIN);
        $this->actingAs(User::query()->findOrFail($user->id), 'web');

        $this->get($this->base().'/pages')->assertRedirect($this->base().'/login');
    }

    public function test_editor_creates_a_page_through_the_form(): void
    {
        $editor = $this->enrolled(ItAccess::EDITOR);
        $this->actingAs($editor, 'it_admin');

        Livewire::test(CreateSitePage::class)
            ->fillForm([
                'slug' => 't-cms-created',
                'status' => ContentStatus::PUBLISHED,
                'title' => ['en' => 'Created in CMS', 'ru' => 'Создано', 'uz' => null],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $page = Page::query()->where('slug', 't-cms-created')->firstOrFail();
        $this->assertSame(['uz'], $page->missingTranslations());
        $this->assertSame('Created in CMS', $this->getJson('/api/it/public/pages/t-cms-created?locale=uz')->json('page.title'));
    }

    public function test_publishing_an_unverified_fact_needs_confirmation(): void
    {
        $editor = $this->enrolled(ItAccess::EDITOR);
        $this->actingAs($editor, 'it_admin');
        $fact = $this->makeFact(['status' => ContentStatus::UNVERIFIED]);

        Livewire::test(EditFact::class, ['record' => $fact->getRouteKey()])
            ->fillForm(['status' => ContentStatus::PUBLISHED])
            ->call('save')
            ->assertHasFormErrors(['confirm_verified']);
        $this->assertSame(ContentStatus::UNVERIFIED, $fact->refresh()->status);

        Livewire::test(EditFact::class, ['record' => $fact->getRouteKey()])
            ->fillForm(['status' => ContentStatus::PUBLISHED, 'confirm_verified' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $fact->refresh();
        $this->assertSame(ContentStatus::PUBLISHED, $fact->status);
        $this->assertSame($editor->id, $fact->verified_by);
    }

    public function test_publishing_a_fact_without_source_is_rejected(): void
    {
        $editor = $this->enrolled(ItAccess::EDITOR);
        $this->actingAs($editor, 'it_admin');
        $fact = $this->makeFact(['status' => ContentStatus::DRAFT, 'source' => 'x']);

        Livewire::test(EditFact::class, ['record' => $fact->getRouteKey()])
            ->fillForm(['status' => ContentStatus::PUBLISHED, 'source' => null, 'source_url' => null])
            ->call('save')
            ->assertHasFormErrors(['status']);

        $this->assertInstanceOf(Fact::class, $fact->refresh());
        $this->assertSame(ContentStatus::DRAFT, $fact->status);
    }

    public function test_lead_status_workflow(): void
    {
        $editor = $this->enrolled(ItAccess::EDITOR);
        $this->actingAs($editor, 'it_admin');
        $lead = Lead::query()->create([
            'company' => 'Acme', 'country' => 'DE', 'sector' => 'software', 'team_size' => '1-10',
            'interest' => 'invest', 'name' => 'N', 'email' => 'n@acme.test', 'locale' => 'en',
            'consent_at' => now(), 'ip_hash' => IpHasher::hash('1.1.1.1'),
        ]);

        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->fillForm(['status' => Lead::STATUS_CONTACTED, 'notes' => 'Called them.'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(Lead::STATUS_CONTACTED, $lead->refresh()->status);

        $this->expectException(ValidationException::class);
        $lead->update(['status' => Lead::STATUS_NEW]);
    }

    public function test_admin_saves_settings(): void
    {
        $admin = $this->enrolled(ItAccess::ADMIN);
        $this->actingAs($admin, 'it_admin');

        Livewire::test(Settings::class)
            ->set('data.contact_email', 'invest@it.example.test')
            ->set('data.show_pdf_downloads', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('invest@it.example.test', Setting::get(Setting::CONTACT_EMAIL));
        $this->assertTrue(Setting::get(Setting::SHOW_PDF_DOWNLOADS));
    }
}
