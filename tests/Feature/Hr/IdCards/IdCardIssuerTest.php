<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\Department;
use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Models\HrProfile;
use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Services\Auth\CentralIdentitySync;
use App\Domains\Hr\Services\IdCards\IdCardService;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * v1.3: guvohnoma-beruvchi roli (global), muddat tugashi, stats/candidates/renew/issue-batch,
 * `hr:id-card-issuer` buyrug'i. Tenant scope konsolda o'chiq — aniq hisoblar uchun
 * `withTenantScopeActive` + `?tenant=` ishlatiladi.
 */
class IdCardIssuerTest extends IdCardTestCase
{
    protected array $connectionsToTransact = ['hr', 'auth'];

    /** @var array<int, string> */
    private array $credentialFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->credentialFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function makeUser(string $role, ?Department $dept = null): User
    {
        $profile = HrProfile::create([
            'login' => 'tst'.str_replace('.', '', uniqid('', true)),
            'name' => 'Test '.$role,
            'password' => 'Xx1!aaaaaaaaaa',
            'department_id' => $dept?->id,
        ]);
        $profile->assignRole($role);
        app(CentralIdentitySync::class)->push($profile->fresh());

        return User::on('auth')->findOrFail($profile->id);
    }

    private function actAs(string $role, ?Department $dept = null, ?Department $tenant = null): User
    {
        $user = $this->makeUser($role, $dept);
        $this->actingAs($user, 'sanctum');
        $this->tenantQuery = $tenant === null ? '' : '?tenant='.$tenant->id;

        return $user;
    }

    /** Query-string bilan URL (tenant parametri `&` bilan qo'shiladi). */
    private function urlWith(string $path, string $query): string
    {
        $tenant = $this->tenantQuery === '' ? '' : '&'.ltrim($this->tenantQuery, '?');

        return '/api/hr/'.$path.'?'.$query.$tenant;
    }

    /** @return array<int, string> */
    private function permsOf(string $role): array
    {
        $roleId = DB::connection('hr')->table('roles')->where('name', $role)->where('guard_name', 'web')->value('id');
        $this->assertNotNull($roleId, "{$role} roli yo'q");

        return DB::connection('hr')->table('role_has_permissions as rhp')
            ->join('permissions as p', 'p.id', '=', 'rhp.permission_id')
            ->where('rhp.role_id', $roleId)->pluck('p.name')->all();
    }

    public function test_role_permissions_matrix(): void
    {
        $this->assertEqualsCanonicalizing(
            ['guvohnoma.view', 'guvohnoma.issue', 'guvohnoma.print', 'guvohnoma.revoke', 'guvohnoma.settings', 'kadrlar.view'],
            $this->permsOf('guvohnoma-beruvchi'),
        );

        foreach (['kadrlar-xodimi', 'tuman-admin'] as $role) {
            $granted = array_values(array_filter($this->permsOf($role), fn (string $p) => str_starts_with($p, 'guvohnoma.')));
            $this->assertSame(['guvohnoma.view'], $granted, $role);
        }

        $viloyat = array_filter($this->permsOf('viloyat-admin'), fn (string $p) => str_starts_with($p, 'guvohnoma.'));
        $this->assertCount(5, $viloyat);
    }

    public function test_kadrlar_xodimi_can_view_but_not_issue(): void
    {
        $employee = $this->employeeWithPhoto();
        $this->actAs('kadrlar-xodimi', $this->childA);

        $this->getJson($this->url('id-cards'))->assertOk();
        $this->postJson($this->url("employees/{$employee->id}/id-cards"))->assertForbidden();
        $this->getJson($this->url('id-cards/candidates'))->assertForbidden();
        $this->postJson($this->url('id-cards/renew'), ['card_ids' => [(string) \Illuminate\Support\Str::uuid()]])->assertForbidden();
        $this->postJson($this->url('id-cards/issue-batch'), ['employee_ids' => [$employee->id]])->assertForbidden();
    }

    public function test_issuer_is_global_and_issues_for_any_hokimlik(): void
    {
        $employee = $this->employeeWithPhoto($this->rootB);
        $this->actAs('guvohnoma-beruvchi');

        $card = $this->issueCard($employee);
        $this->assertSame($employee->hokimlik_id, IdCard::withoutGlobalScopes()->find($card['id'])->hokimlik_id);
        $this->assertSame($this->rootB->name_cyr, $card['hokimlik_name']);

        $this->withTenantScopeActive(function () use ($card) {
            $ids = collect($this->getJson($this->url('id-cards'))->assertOk()->json('cards.data'))->pluck('id');
            $this->assertTrue($ids->contains($card['id']));
        });
    }

    public function test_issuer_tenant_query_narrows_the_view(): void
    {
        $inB = $this->insertCard($this->employeeWithPhoto($this->rootB));
        $inA = $this->insertCard($this->employeeWithPhoto($this->rootA));
        $this->actAs('guvohnoma-beruvchi', null, $this->rootA);

        $this->withTenantScopeActive(function () use ($inA, $inB) {
            $ids = collect($this->getJson($this->url('id-cards'))->assertOk()->json('cards.data'))->pluck('id');
            $this->assertTrue($ids->contains($inA->id));
            $this->assertFalse($ids->contains($inB->id));
        });
    }

    public function test_issuer_settings_still_require_tenant_and_cannot_edit_employees(): void
    {
        $employee = $this->employeeWithPhoto();
        $this->actAs('guvohnoma-beruvchi');

        $this->postJson($this->url('id-card-settings'), ['signer_title' => 'HOKIM'])->assertStatus(422)->assertJsonValidationErrors('tenant');

        $this->tenantQuery = '?tenant='.$this->rootA->id;
        $this->postJson($this->url('id-card-settings'), ['signer_title' => 'HOKIM'])->assertOk();

        $this->tenantQuery = '';
        $this->getJson($this->url("employees/{$employee->id}"))->assertForbidden();
        $this->multipartUpdate($employee, $this->payload())->assertForbidden();
    }

    public function test_presenter_days_left_and_expiring_soon(): void
    {
        $this->asAdmin($this->rootA);
        $soon = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->addDays(10)]);
        $far = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->addDays(60)]);
        $expired = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->subDays(3)]);
        $revoked = $this->insertCard($this->employeeWithPhoto(), ['status' => 'revoked']);

        $list = collect($this->getJson($this->urlWith('id-cards', 'ids='.implode(',', [$soon->id, $far->id, $expired->id, $revoked->id])))
            ->assertOk()->json('cards.data'))->keyBy('id');

        $this->assertSame([10, true], [$list[$soon->id]['days_left'], $list[$soon->id]['expiring_soon']]);
        $this->assertSame([60, false], [$list[$far->id]['days_left'], $list[$far->id]['expiring_soon']]);
        $this->assertSame([-3, false], [$list[$expired->id]['days_left'], $list[$expired->id]['expiring_soon']]);
        $this->assertSame([null, false], [$list[$revoked->id]['days_left'], $list[$revoked->id]['expiring_soon']]);
        $this->assertSame($this->rootA->name_cyr, $list[$soon->id]['hokimlik_name']);
    }

    public function test_status_expiring_filter_and_warning_days_config(): void
    {
        $this->asAdmin($this->rootA);
        $soon = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->addDays(10)]);
        $far = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->addDays(60)]);
        $expired = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->subDay()]);

        $this->withTenantScopeActive(function () use ($soon, $far, $expired) {
            $ids = fn () => collect($this->getJson($this->urlWith('id-cards', 'status=expiring'))->assertOk()->json('cards.data'))->pluck('id')->all();

            $this->assertSame([$soon->id], $ids());

            config(['hr.id_card.expiry_warning_days' => 90]);
            $this->assertEqualsCanonicalizing([$soon->id, $far->id], $ids());
            $this->assertNotContains($expired->id, $ids());
        });
    }

    public function test_stats_counts(): void
    {
        $this->actAs('guvohnoma-beruvchi', null, $this->rootA);
        $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->addDays(60)]);
        $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->addDays(10)]);
        $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->subDays(2)]);
        $this->insertCard($this->employeeWithPhoto(), ['status' => 'revoked']);
        $this->insertCard($this->employeeWithPhoto(), ['status' => 'lost']);
        $this->employeeWithPhoto();
        $archived = $this->employeeWithPhoto();
        $archived->delete();
        $this->employeeIn($this->rootB); // boshqa hokimlik — hisobga kirmaydi

        $this->withTenantScopeActive(function () {
            $this->getJson($this->url('id-cards/stats'))->assertOk()->assertExactJson(['stats' => [
                'active' => 2, 'expiring' => 1, 'expired' => 1, 'revoked' => 1, 'lost' => 1,
                'without_card' => 4, // muddati o'tgan + bekor + yo'qolgan + kartasiz (arxivdagi emas)
                'warning_days' => 30,
            ]]);
        });
    }

    public function test_candidates_exclude_employees_with_active_card(): void
    {
        $withActive = $this->employeeWithPhoto($this->rootA, ['last_name_cyr' => 'Актив']);
        $this->insertCard($withActive);
        $expired = $this->employeeWithPhoto($this->rootA, ['last_name_cyr' => 'Муддат']);
        $this->insertCard($expired, ['expires_at' => today()->subDay()]);
        $noPhoto = Employee::factory()->forTenant($this->rootA->id)->create(['last_name_cyr' => 'Расмсиз', 'photo_path' => null]);
        $archived = $this->employeeWithPhoto($this->rootA, ['last_name_cyr' => 'Архив']);
        $archived->delete();
        $this->actAs('guvohnoma-beruvchi', null, $this->rootA);

        $this->withTenantScopeActive(function () use ($withActive, $expired, $noPhoto, $archived) {
            $rows = collect($this->getJson($this->url('id-cards/candidates'))->assertOk()->json('employees.data'))->keyBy('id');

            $this->assertFalse($rows->has($withActive->id));
            $this->assertFalse($rows->has($archived->id));
            $this->assertTrue($rows[$expired->id]['has_photo']);
            $this->assertSame('expired', $rows[$expired->id]['last_card']['effective_status']);
            $this->assertFalse($rows[$noPhoto->id]['has_photo']);
            $this->assertNull($rows[$noPhoto->id]['last_card']);
            $this->assertSame($this->rootA->name_cyr, $rows[$noPhoto->id]['hokimlik_name']);

            $found = $this->getJson($this->urlWith('id-cards/candidates', 'search='.urlencode('Расмсиз')))->assertOk()->json('employees.data');
            $this->assertSame([$noPhoto->id], array_column($found, 'id'));
        });
    }

    public function test_renew_expired_and_expiring_but_skip_others(): void
    {
        $expired = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->subDays(5)]);
        $soon = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->addDays(7)]);
        $fresh = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->addYears(2)]);
        $revoked = $this->insertCard($this->employeeWithPhoto(), ['status' => 'revoked']);
        $this->actAs('guvohnoma-beruvchi');

        $response = $this->postJson($this->url('id-cards/renew'), [
            'card_ids' => [$expired->id, $soon->id, $fresh->id, $revoked->id],
        ])->assertOk();

        $renewed = collect($response->json('renewed'));
        $this->assertEqualsCanonicalizing([$expired->employee_id, $soon->employee_id], $renewed->pluck('employee_id')->all());
        $this->assertTrue($renewed->every(fn ($c) => $c['effective_status'] === 'active' && $c['days_left'] > 365));

        $skipped = collect($response->json('skipped'))->keyBy('card_id');
        $this->assertEqualsCanonicalizing([$fresh->id, $revoked->id], $skipped->keys()->all());
        $this->assertNotSame('', $skipped[$fresh->id]['reason']);

        $this->assertSame('revoked', $expired->fresh()->status);
        $this->assertSame(IdCardService::RENEW_REASON, $expired->fresh()->revoke_reason);
        $this->assertSame('active', $fresh->fresh()->status);
        $this->assertDatabaseHas('employee_id_card_events', ['card_id' => $expired->id, 'action' => 'reissued'], 'hr');
    }

    public function test_renew_without_photo_goes_to_skipped_and_others_continue(): void
    {
        $noPhotoEmployee = Employee::factory()->forTenant($this->rootA->id)->create(['photo_path' => null]);
        $bad = $this->insertCard($noPhotoEmployee, ['expires_at' => today()->subDay()]);
        $good = $this->insertCard($this->employeeWithPhoto(), ['expires_at' => today()->subDay()]);
        $this->actAs('guvohnoma-beruvchi');

        $response = $this->postJson($this->url('id-cards/renew'), ['card_ids' => [$bad->id, $good->id]])->assertOk();

        $this->assertSame([$good->employee_id], array_column($response->json('renewed'), 'employee_id'));
        $this->assertSame([$bad->id], array_column($response->json('skipped'), 'card_id'));
        $this->assertSame('active', $bad->fresh()->status); // rollback — eski karta tegilmagan
    }

    public function test_renew_validation(): void
    {
        $this->actAs('guvohnoma-beruvchi');

        $this->postJson($this->url('id-cards/renew'), ['card_ids' => []])->assertStatus(422);
        $this->postJson($this->url('id-cards/renew'), ['card_ids' => ['nope']])->assertStatus(422);
        $this->postJson($this->url('id-cards/issue-batch'), ['employee_ids' => array_fill(0, 101, (string) \Illuminate\Support\Str::uuid())])->assertStatus(422);
    }

    public function test_issue_batch_skips_no_photo_and_already_has_card(): void
    {
        $ok = $this->employeeWithPhoto();
        $okExpired = $this->employeeWithPhoto();
        $this->insertCard($okExpired, ['expires_at' => today()->subDay()]);
        $noPhoto = Employee::factory()->forTenant($this->rootB->id)->create(['photo_path' => null]);
        $has = $this->employeeWithPhoto();
        $this->insertCard($has);
        $archived = $this->employeeWithPhoto();
        $archived->delete();
        $this->actAs('guvohnoma-beruvchi');

        $response = $this->postJson($this->url('id-cards/issue-batch'), [
            'employee_ids' => [$ok->id, $okExpired->id, $noPhoto->id, $has->id, $archived->id],
            'validity_years' => 2,
        ])->assertOk();

        $issued = collect($response->json('issued'));
        $this->assertEqualsCanonicalizing([$ok->id, $okExpired->id], $issued->pluck('employee_id')->all());
        $this->assertSame(today()->addYears(2)->format('Y-m-d'), $issued->first()['expires_at']);

        $skipped = collect($response->json('skipped'))->pluck('reason', 'employee_id');
        $this->assertEqualsCanonicalizing([$noPhoto->id, $has->id, $archived->id], $skipped->keys()->all());
        $this->assertSame(1, IdCard::withoutGlobalScopes()->where('employee_id', $has->id)->count());
        $this->assertSame(0, IdCard::withoutGlobalScopes()->where('employee_id', $noPhoto->id)->count());
    }

    private function credentialsFile(string $login): string
    {
        $file = storage_path('app/private/credentials/'.$login.'.txt');
        $this->credentialFiles[] = $file;

        return $file;
    }

    public function test_command_creates_account_with_credentials_file_and_no_password_output(): void
    {
        $login = 'issuer'.str_replace('.', '', uniqid('', true));
        $file = $this->credentialsFile($login);

        $this->assertSame(0, Artisan::call('hr:id-card-issuer', ['login' => $login, '--name' => 'Test Beruvchi']));
        $output = Artisan::output();

        $this->assertFileExists($file);
        $this->assertSame(1, preg_match('/^password: (.+)$/m', (string) file_get_contents($file), $m));
        $password = trim($m[1]);
        $this->assertSame(16, strlen($password));
        $this->assertStringNotContainsString($password, $output);

        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        }

        $profile = HrProfile::query()->where('login', $login)->firstOrFail();
        $this->assertSame('Test Beruvchi', $profile->name);
        $this->assertTrue($profile->hasRole('guvohnoma-beruvchi'));
        $this->assertTrue(Hash::check($password, $profile->password));

        $auth = DB::connection('auth')->table('users')->where('login', $login)->first();
        $this->assertSame($profile->id, $auth->id);
        $this->assertTrue((bool) $auth->is_active);
        $this->assertTrue(Hash::check($password, $auth->password));

        $systemId = DB::connection('auth')->table('systems')->where('code', 'xbt')->value('id');
        $access = DB::connection('auth')->table('user_system_access')->where('user_id', $profile->id)->where('system_id', $systemId)->first();
        $this->assertNotNull($access);
        $this->assertSame('guvohnoma-beruvchi', $access->role);
        $this->assertTrue((bool) $access->is_active);
        $this->assertSame('App\Models\User', DB::connection('hr')->table('model_has_roles')->where('model_id', $profile->id)->value('model_type'));
    }

    public function test_command_is_idempotent_and_reset_password_rotates(): void
    {
        $login = 'issuer'.str_replace('.', '', uniqid('', true));
        $file = $this->credentialsFile($login);

        Artisan::call('hr:id-card-issuer', ['login' => $login]);
        $first = (string) file_get_contents($file);
        $hash = HrProfile::query()->where('login', $login)->value('password');

        $this->assertSame(0, Artisan::call('hr:id-card-issuer', ['login' => $login]));
        $this->assertSame($first, (string) file_get_contents($file));
        $this->assertSame($hash, HrProfile::query()->where('login', $login)->value('password'));
        $this->assertSame(1, HrProfile::query()->where('login', $login)->count());
        $this->assertSame(1, DB::connection('hr')->table('model_has_roles')->where('model_id', HrProfile::query()->where('login', $login)->value('id'))->count());

        $this->assertSame(0, Artisan::call('hr:id-card-issuer', ['login' => $login, '--reset-password' => true]));
        $second = (string) file_get_contents($file);
        $this->assertNotSame($first, $second);
        preg_match('/^password: (.+)$/m', $second, $m);
        $profile = HrProfile::query()->where('login', $login)->firstOrFail();
        $this->assertTrue(Hash::check(trim($m[1]), $profile->password));
        $this->assertTrue(Hash::check(trim($m[1]), DB::connection('auth')->table('users')->where('login', $login)->value('password')));
    }

    public function test_command_without_options_prints_no_password_and_validates_login(): void
    {
        $login = 'issuer'.str_replace('.', '', uniqid('', true));
        $file = $this->credentialsFile($login);

        $this->assertSame(0, Artisan::call('hr:id-card-issuer', ['login' => $login]));
        $this->assertFileExists($file);
        preg_match('/^password: (.+)$/m', (string) file_get_contents($file), $m);
        $this->assertStringNotContainsString(trim($m[1]), Artisan::output());

        $this->assertSame(1, Artisan::call('hr:id-card-issuer', ['login' => '../bad']));
        $this->expectException(\Symfony\Component\Console\Exception\InvalidOptionException::class);
        Artisan::call('hr:id-card-issuer', ['login' => $login, '--password' => 'x']);
    }

    public function test_command_refuses_existing_login_with_another_role(): void
    {
        $user = $this->makeUser('kadrlar-xodimi', $this->childA);
        $login = HrProfile::query()->whereKey($user->id)->value('login');

        $this->assertSame(1, Artisan::call('hr:id-card-issuer', ['login' => $login]));
        $roles = HrProfile::query()->whereKey($user->id)->firstOrFail()->getRoleNames()->all();
        $this->assertSame(['kadrlar-xodimi'], $roles);
    }

    public function test_command_adopts_issuer_only_profile_without_touching_password(): void
    {
        $user = $this->makeUser('guvohnoma-beruvchi');
        $login = HrProfile::query()->whereKey($user->id)->value('login');
        $hash = HrProfile::query()->whereKey($user->id)->value('password');

        $this->assertSame(0, Artisan::call('hr:id-card-issuer', ['login' => $login]));
        $this->assertSame($hash, HrProfile::query()->whereKey($user->id)->value('password'));
        $this->assertSame(['guvohnoma-beruvchi'], HrProfile::query()->whereKey($user->id)->firstOrFail()->getRoleNames()->all());
    }
}
