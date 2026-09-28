<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\It\Database\Seeders\ItDemoCatalogueSeeder;
use App\Domains\It\Database\Seeders\ItDevSeeder;
use App\Domains\It\Models\AdminSecurity;
use App\Domains\It\Models\AuditEntry;
use App\Domains\It\Models\Fact;
use App\Domains\It\Models\Lead;
use App\Domains\It\Models\Resident;
use App\Domains\It\Support\ContentStatus;
use App\Domains\It\Support\IpHasher;
use App\Domains\It\Support\ItAccess;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * it:make-user, role resolution, demo-data production guard, fact publish
 * invariant, audit trail (with PII redaction) and encrypted MFA secrets.
 */
final class AccountsAndAuditTest extends ItTestCase
{
    public function test_make_user_creates_account_and_grants_role(): void
    {
        $this->itSystemId();
        $login = 'it_new_'.Str::lower(Str::random(6));

        $this->artisan('it:make-user', ['login' => $login, '--role' => 'it_admin', '--name' => 'New Admin'])
            ->expectsOutputToContain('Password:')
            ->assertSuccessful();

        $user = User::query()->where('login', $login)->firstOrFail();
        $this->assertSame('New Admin', $user->name);
        $this->assertSame(ItAccess::ADMIN, app(ItAccess::class)->roleFor($user));
    }

    public function test_make_user_grants_existing_account_without_touching_password(): void
    {
        $existing = $this->makeUser();
        $hash = DB::connection('auth')->table('users')->where('id', $existing->id)->value('password');

        $this->artisan('it:make-user', ['login' => $existing->login, '--role' => 'it_viewer', '--password' => 'another-long-password'])
            ->expectsOutputToContain('--password ignored')
            ->assertSuccessful();

        $this->assertSame($hash, DB::connection('auth')->table('users')->where('id', $existing->id)->value('password'));
        $this->assertSame(ItAccess::VIEWER, app(ItAccess::class)->roleFor($existing));

        // Re-grant changes the role.
        $this->artisan('it:make-user', ['login' => $existing->login, '--role' => 'it_editor'])->assertSuccessful();
        app(ItAccess::class)->forget($existing);
        $this->assertSame(ItAccess::EDITOR, app(ItAccess::class)->roleFor($existing));
    }

    public function test_make_user_validates_role_and_password(): void
    {
        $this->itSystemId();

        $this->artisan('it:make-user', ['login' => 'it_bad_role', '--role' => 'it_god'])->assertFailed();
        $this->artisan('it:make-user', ['login' => 'it_short_pw', '--password' => 'short'])->assertFailed();
        $this->assertFalse(User::query()->where('login', 'it_short_pw')->exists());
    }

    public function test_unknown_or_inactive_grant_gives_no_role(): void
    {
        $unknown = $this->makeUser('it_superuser');
        $this->assertNull(app(ItAccess::class)->roleFor($unknown));

        $inactiveAccount = $this->makeUser(ItAccess::ADMIN, active: false);
        $this->assertFalse(app(ItAccess::class)->canEnterCms($inactiveAccount));

        $revoked = $this->makeUser(ItAccess::EDITOR);
        DB::connection('auth')->table('user_system_access')->where('user_id', $revoked->id)->update(['is_active' => false]);
        $this->assertNull((new ItAccess)->roleFor($revoked));
    }

    public function test_demo_seeders_refuse_to_run_outside_local(): void
    {
        $this->assertTrue(app()->environment('testing'));

        foreach ([ItDemoCatalogueSeeder::class, ItDevSeeder::class] as $seeder) {
            try {
                app($seeder)->setContainer(app())->__invoke();
                $this->fail($seeder.' must refuse outside APP_ENV=local');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('APP_ENV=local', $e->getMessage());
            }
        }

        $this->assertFalse(Resident::query()->where('slug', 'demo_acme_soft')->where('created_at', '>=', now()->subMinute())->exists());
    }

    public function test_demo_rows_are_refused_in_production(): void
    {
        $this->app['env'] = 'production';

        try {
            $this->expectException(RuntimeException::class);
            Resident::query()->create(['slug' => 'demo_sneaky', 'name' => 'demo_sneaky', 'status' => ContentStatus::PUBLISHED]);
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_demo_catalogue_in_local(): void
    {
        $this->app['env'] = 'local';

        try {
            app(ItDemoCatalogueSeeder::class)->setContainer(app())->__invoke();
        } finally {
            $this->app['env'] = 'testing';
        }

        $this->assertTrue(Resident::query()->where('slug', 'demo_acme_soft')->published()->exists());
        $slugs = collect($this->getJson('/api/it/public/residents')->json('data'))->pluck('slug');
        $this->assertContains('demo_acme_soft', $slugs);
    }

    public function test_unverified_fact_needs_explicit_verification_to_publish(): void
    {
        $fact = $this->makeFact(['status' => ContentStatus::UNVERIFIED]);

        $fact->status = ContentStatus::PUBLISHED;
        try {
            $fact->save();
            $this->fail('publishing an unverified fact without verification must fail');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $user = $this->makeUser(ItAccess::EDITOR);
        $fact->refresh();
        $fact->status = ContentStatus::PUBLISHED;
        $fact->markVerified($user->id)->save();

        $fact->refresh();
        $this->assertSame(ContentStatus::PUBLISHED, $fact->status);
        $this->assertSame($user->id, $fact->verified_by);
    }

    public function test_published_fact_needs_a_source(): void
    {
        $this->expectException(ValidationException::class);

        $this->makeFact(['source' => null, 'source_url' => null]);
    }

    public function test_writes_are_audited_with_diff_and_actor(): void
    {
        $user = $this->makeUser(ItAccess::EDITOR);
        $this->actingAs($user, 'it_admin');

        $fact = $this->makeFact(['label' => ['en' => 'Old', 'ru' => 'Old', 'uz' => 'Old']]);
        $fact->label = ['en' => 'New', 'ru' => 'Old', 'uz' => 'Old'];
        $fact->save();

        $entries = AuditEntry::query()->where('auditable_type', 'Fact')->where('auditable_id', $fact->id)->orderBy('id')->get();

        $this->assertSame(['created', 'updated'], $entries->pluck('action')->all());
        $this->assertSame($user->id, $entries[1]->user_id);
        $this->assertSame($user->login, $entries[1]->user_login);
        $this->assertSame('Old', $entries[1]->changes['label']['old']['en']);
        $this->assertSame('New', $entries[1]->changes['label']['new']['en']);
        $this->assertArrayNotHasKey('updated_at', $entries[1]->changes);
    }

    public function test_lead_pii_is_redacted_in_audit(): void
    {
        $lead = Lead::query()->create([
            'company' => 'Acme', 'country' => 'DE', 'sector' => 'software', 'team_size' => '1-10',
            'interest' => 'invest', 'name' => 'Secret Name', 'email' => 'secret@acme.test', 'locale' => 'en',
            'consent_at' => now(), 'ip_hash' => IpHasher::hash('1.2.3.4'),
        ]);

        $entry = AuditEntry::query()->where('auditable_type', 'Lead')->where('auditable_id', $lead->id)->firstOrFail();

        $this->assertSame('[redacted]', $entry->changes['email']);
        $this->assertSame('[redacted]', $entry->changes['name']);
        $this->assertSame('Acme', $entry->changes['company']);
        $this->assertStringNotContainsString('secret@acme.test', json_encode($entry->changes));
    }

    public function test_audit_log_is_append_only(): void
    {
        $this->makeFact();
        $entry = AuditEntry::query()->latest('id')->firstOrFail();

        $this->expectException(QueryException::class);
        DB::connection('it')->transaction(fn () => AuditEntry::query()->whereKey($entry->id)->update(['action' => 'forged']));
    }

    public function test_mfa_secrets_are_encrypted_outside_auth_users(): void
    {
        $user = $this->makeUser(ItAccess::ADMIN);

        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes([Hash::make('code-1'), Hash::make('code-2')]);

        $raw = DB::connection('it')->table('admin_security')->where('user_id', $user->id)->first();
        $this->assertNotNull($raw);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', (string) $raw->app_authentication_secret);
        $this->assertSame('JBSWY3DPEHPK3PXP', decrypt($raw->app_authentication_secret, false));

        $fresh = $user->fresh();
        $this->assertSame('JBSWY3DPEHPK3PXP', $fresh->getAppAuthenticationSecret());
        $this->assertCount(2, $fresh->getAppAuthenticationRecoveryCodes());
        $this->assertSame($user->login, $fresh->getAppAuthenticationHolderName());

        $columns = DB::connection('auth')->getSchemaBuilder()->getColumnListing('users');
        $this->assertNotContains('app_authentication_secret', $columns);

        $audit = AuditEntry::query()->where('auditable_type', 'AdminSecurity')->where('auditable_id', $user->id)->get();
        $this->assertNotEmpty($audit);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $audit->toJson());

        $user->saveAppAuthenticationSecret(null);
        $this->assertNull(AdminSecurity::query()->findOrFail($user->id)->app_authentication_secret);
    }
}
