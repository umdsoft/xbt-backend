<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\Department;
use App\Domains\Hr\Models\HrProfile;
use App\Domains\Hr\Services\Auth\CentralIdentitySync;
use App\Domains\Hr\Support\Authorization\RoleHierarchy;
use App\Models\User;

/** guvohnoma-beruvchi (global) uchun deny-by-default allowlist (hr.issuer-scope). */
class IssuerScopeTest extends IdCardTestCase
{
    protected array $connectionsToTransact = ['hr', 'auth'];

    private const DENIED = 'Бу бўлим гувоҳнома берувчи учун ёпиқ.';

    /** @param array<int, string> $roles */
    private function actAs(array $roles, ?Department $dept = null): void
    {
        $profile = HrProfile::create([
            'login' => 'tst'.str_replace('.', '', uniqid('', true)),
            'name' => 'Test '.implode('+', $roles),
            'password' => 'Xx1!aaaaaaaaaa',
            'department_id' => $dept?->id,
        ]);
        foreach ($roles as $role) {
            $profile->assignRole($role);
        }
        app(CentralIdentitySync::class)->push($profile->fresh());
        $this->actingAs(User::on('auth')->findOrFail($profile->id), 'sanctum');
        $this->tenantQuery = '';
    }

    public function test_issuer_allowed_routes(): void
    {
        $employee = $this->employeeWithPhoto();
        $this->actAs(['guvohnoma-beruvchi']);

        $this->withTenantScopeActive(function () use ($employee) {
            $this->getJson($this->url('me'))->assertOk();
            $this->getJson($this->url('employees'))->assertOk();
            $this->getJson($this->url("employees/{$employee->id}/photo"))->assertOk();
            $this->getJson($this->url('id-cards/stats'))->assertOk();
            $this->getJson($this->url('id-cards/candidates'))->assertOk();
            $this->getJson($this->url('id-cards'))->assertOk();
            $this->getJson($this->url('catalogs/regions'))->assertOk();
        });
    }

    public function test_issuer_cannot_view_employee_detail(): void
    {
        $employee = $this->employeeWithPhoto();
        $this->actAs(['guvohnoma-beruvchi']);

        $this->getJson($this->url("employees/{$employee->id}"))->assertForbidden()->assertJsonPath('message', self::DENIED);
        $this->getJson($this->url('employees'))->assertOk();
        $this->getJson($this->url("employees/{$employee->id}/photo"))->assertOk();
    }

    public function test_issuer_write_on_employees_is_forbidden(): void
    {
        $employee = $this->employeeWithPhoto();
        $this->actAs(['guvohnoma-beruvchi']);

        $this->postJson($this->url('employees'), [])->assertForbidden()->assertJsonPath('message', self::DENIED);
        $this->putJson($this->url("employees/{$employee->id}"), [])->assertForbidden()->assertJsonPath('message', self::DENIED);
        $this->deleteJson($this->url("employees/{$employee->id}"))->assertForbidden()->assertJsonPath('message', self::DENIED);
    }

    public function test_issuer_is_denied_everything_else(): void
    {
        $this->actAs(['guvohnoma-beruvchi']);

        foreach (['dashboard', 'appeals', 'topshiriqlar', 'meetings', 'councils', 'audit', 'users', 'organizations', 'events', 'control-plans'] as $path) {
            $this->getJson($this->url($path))->assertForbidden()->assertJsonPath('message', self::DENIED);
        }
    }

    public function test_issuer_with_extra_role_keeps_normal_behaviour(): void
    {
        $this->actAs(['guvohnoma-beruvchi', 'viloyat-admin']);

        $this->getJson($this->url('dashboard'))->assertOk();
    }

    public function test_kadrlar_xodimi_is_unchanged(): void
    {
        $this->actAs(['kadrlar-xodimi'], $this->childA);

        $this->getJson($this->url('dashboard'))->assertOk();
        $this->getJson($this->url('employees'))->assertOk();
    }

    public function test_mixed_issuer_and_tenant_role_is_tenant_scoped(): void
    {
        $mine = $this->employeeWithPhoto($this->rootA);
        $foreign = $this->employeeWithPhoto($this->rootB);
        $this->actAs(['guvohnoma-beruvchi', 'kadrlar-xodimi'], $this->childA);

        $profile = HrProfile::query()->where('name', 'Test guvohnoma-beruvchi+kadrlar-xodimi')->latest('created_at')->firstOrFail();
        $this->assertFalse(RoleHierarchy::isGlobal($profile));

        $this->getJson($this->url('dashboard'))->assertOk();
        $this->withTenantScopeActive(function () use ($mine, $foreign) {
            $this->getJson($this->url("employees/{$mine->id}"))->assertOk();
            $this->getJson($this->url("employees/{$foreign->id}"))->assertStatus(404);
            $ids = collect($this->getJson($this->url('employees'))->assertOk()->json('employees.data'))->pluck('id');
            $this->assertFalse($ids->contains($foreign->id));

            // `?tenant=` boshqa hokimlikka — global emas, e'tiborga olinmaydi (o'z tenanti).
            $this->tenantQuery = '?tenant='.$this->rootB->id;
            $this->getJson($this->url("employees/{$foreign->id}"))->assertStatus(404);
            $this->postJson($this->url('tenant/switch'), ['tenant_id' => $this->rootB->id])->assertForbidden();
        });
    }

    public function test_mixed_user_rank_is_not_elevated_by_issuer_role(): void
    {
        $mixed = HrProfile::create(['login' => 'tst'.str_replace('.', '', uniqid('', true)), 'name' => 'm', 'password' => 'Xx1!aaaaaaaaaa']);
        $mixed->assignRole('tuman-admin');
        $mixed->assignRole('guvohnoma-beruvchi');
        $other = HrProfile::create(['login' => 'tst'.str_replace('.', '', uniqid('', true)), 'name' => 'o', 'password' => 'Xx1!aaaaaaaaaa']);
        $other->assignRole('tuman-admin');
        $issuer = HrProfile::create(['login' => 'tst'.str_replace('.', '', uniqid('', true)), 'name' => 'i', 'password' => 'Xx1!aaaaaaaaaa']);
        $issuer->assignRole('guvohnoma-beruvchi');

        $this->assertSame(70, RoleHierarchy::rank($mixed->fresh()));
        $this->assertSame(80, RoleHierarchy::rank($issuer->fresh()));
        $this->assertFalse(RoleHierarchy::canManage($mixed->fresh(), $other->fresh()));
        $this->assertFalse(RoleHierarchy::canAssign($mixed->fresh(), 'tuman-admin'));
        $this->assertTrue(RoleHierarchy::isGlobal($issuer->fresh()));
        $this->assertFalse(RoleHierarchy::isGlobal($mixed->fresh()));
    }
}
