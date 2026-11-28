<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\Employees;

use App\Domains\Hr\Models\Department;
use App\Domains\Hr\Models\District;
use App\Domains\Hr\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Xodimlar API testlari uchun umumiy asos. Hamma yozuv `hr` tranzaksiyasida
 * (DatabaseTransactions) — test oxirida qaytariladi. Aktyor — seed super-admin;
 * tenant `?tenant=<id>` orqali o'rnatiladi (EnsureHrContext).
 */
abstract class EmployeeApiTestCase extends TestCase
{
    use DatabaseTransactions;

    /** @var array<int, string> */
    protected array $connectionsToTransact = ['hr'];

    protected Department $rootA;

    protected Department $childA;

    protected Department $rootB;

    protected string $tenantQuery = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (District::query()->doesntExist()) {
            $this->markTestSkipped('regions/districts seed yoq.');
        }

        $this->rootA = $this->dept('TEST hokimlik A');
        $this->childA = $this->dept('TEST kompleks A', $this->rootA->id);
        $this->rootB = $this->dept('TEST hokimlik B');
    }

    protected function dept(string $name, ?string $parentId = null): Department
    {
        return Department::create([
            'parent_id' => $parentId,
            'name_cyr' => $name.' '.uniqid(),
            'name_lat' => $name,
            'type' => $parentId === null ? 'hokimlik' : 'kompleks',
        ]);
    }

    protected function superAdmin(): User
    {
        $id = DB::connection('hr')->table('model_has_roles as mhr')
            ->join('roles as r', 'r.id', '=', 'mhr.role_id')
            ->where('r.name', 'super-admin')
            ->value('mhr.model_id');

        $user = $id === null ? null : User::on('auth')->find($id);
        if ($user === null) {
            $this->markTestSkipped('super-admin foydalanuvchisi yoq.');
        }

        return $user;
    }

    /** @return array<string, mixed> */
    protected function payload(array $override = []): array
    {
        $d = District::query()->firstOrFail();

        return array_merge([
            'last_name_cyr' => 'Каримов',
            'first_name_cyr' => 'Азим',
            'middle_name_cyr' => 'Рахимович',
            'current_position' => 'Мутахассис',
            'birth_date' => '1990-01-01',
            'birth_place' => 'Урганч шаҳри',
            'birth_region_id' => $d->region_id,
            'birth_district_id' => $d->id,
            'nationality' => 'ўзбек',
            'party_affiliation' => 'йўқ',
            'education_level' => 'олий',
            'education_completion' => 'Урганч давлат университети',
            'specialty_by_education' => 'Иқтисодчи',
            'academic_degree' => 'йўқ',
            'academic_title' => 'йўқ',
            'foreign_languages' => 'йўқ',
            'state_awards' => 'тақдирланмаган',
            'elected_body_member' => 'йўқ',
        ], $override);
    }

    /** @return array<string, mixed> */
    protected function workRow(array $o = []): array
    {
        return array_merge([
            'start_year' => 2010,
            'end_year' => 2015,
            'organization_full' => 'Хоразм вилояти ҳокимлиги',
            'position_full' => 'Бош мутахассис',
        ], $o);
    }

    /** @return array<string, mixed> */
    protected function relativeRow(array $o = []): array
    {
        return array_merge([
            'relationship_type' => 'Отаси',
            'full_name_cyr' => 'Каримов Рахим Азимович',
            'birth_year' => 1960,
            'birth_place' => 'Урганч шаҳри',
            'is_deceased' => 0,
            'workplace_and_position' => 'Нафақада',
            'residence_full' => 'Урганч шаҳри, Мустақиллик кўчаси',
        ], $o);
    }

    protected function employeeIn(Department $root): Employee
    {
        return Employee::factory()->forTenant($root->id)->create();
    }

    protected function asAdmin(?Department $tenant = null): static
    {
        $this->actingAs($this->superAdmin(), 'sanctum');
        $this->tenantQuery = $tenant === null ? '' : '?tenant='.$tenant->id;

        return $this;
    }

    protected function url(string $path): string
    {
        return '/api/hr/'.$path.$this->tenantQuery;
    }

    /** Multipart PUT (frontend kabi: POST + _method=PUT). */
    protected function multipartUpdate(Employee $e, array $data)
    {
        return $this->post($this->url("employees/{$e->id}"), $data + ['_method' => 'PUT'], ['Accept' => 'application/json']);
    }
}
