<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\Department;
use App\Domains\Hr\Models\HrProfile;
use App\Domains\Hr\Services\Auth\CentralIdentitySync;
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
            $this->getJson($this->url("employees/{$employee->id}"))->assertOk();
            $this->getJson($this->url('id-cards/stats'))->assertOk();
            $this->getJson($this->url('id-cards/candidates'))->assertOk();
            $this->getJson($this->url('id-cards'))->assertOk();
            $this->getJson($this->url('catalogs/regions'))->assertOk();
        });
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
}
