<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\Employees;

use App\Domains\Hr\Actions\Relatives\SaveRelativesAction;
use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Models\Position;

class EmployeeCreateTest extends EmployeeApiTestCase
{
    public function test_create_with_nested_lists_derives_root_hokimlik_from_child_department(): void
    {
        $res = $this->asAdmin()->postJson($this->url('employees'), $this->payload([
            'department_id' => $this->childA->id,
            'jshshir' => '12345678901234',
            'passport_series' => 'AB',
            'passport_number' => '1234567',
            'work_history' => [$this->workRow(), $this->workRow(['start_year' => 2016, 'end_year' => null])],
            'relatives' => [$this->relativeRow()],
        ]));

        $res->assertCreated();
        $employee = Employee::withoutTenantScope()->findOrFail($res->json('employee.id'));
        $this->assertSame($this->rootA->id, $employee->hokimlik_id);
        $this->assertSame(2, $employee->workHistory()->count());
        $this->assertSame(1, $employee->relatives()->count());
    }

    public function test_create_in_tenant_context_without_department_uses_tenant(): void
    {
        $res = $this->asAdmin($this->rootB)->postJson($this->url('employees'), $this->payload());

        $res->assertCreated();
        $this->assertSame($this->rootB->id, Employee::withoutTenantScope()->findOrFail($res->json('employee.id'))->hokimlik_id);
    }

    public function test_global_admin_without_tenant_or_department_gets_422(): void
    {
        $this->asAdmin()->postJson($this->url('employees'), $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('department_id');
    }

    public function test_array_department_id_gets_422_not_500(): void
    {
        $this->asAdmin($this->rootA)->postJson($this->url('employees'), $this->payload([
            'department_id' => ['x'],
        ]))->assertStatus(422)->assertJsonValidationErrors('department_id');
    }

    public function test_non_uuid_department_id_gets_422(): void
    {
        $this->asAdmin($this->rootA)->postJson($this->url('employees'), $this->payload([
            'department_id' => 'abc',
        ]))->assertStatus(422)->assertJsonValidationErrors('department_id');
    }

    public function test_non_uuid_and_array_position_id_get_422(): void
    {
        $this->asAdmin($this->rootA)->postJson($this->url('employees'), $this->payload([
            'position_id' => 'abc',
        ]))->assertStatus(422)->assertJsonValidationErrors('position_id');

        $this->asAdmin($this->rootA)->postJson($this->url('employees'), $this->payload([
            'position_id' => ['x'],
        ]))->assertStatus(422)->assertJsonValidationErrors('position_id');
    }

    public function test_department_of_other_tenant_is_rejected(): void
    {
        $this->asAdmin($this->rootB)->postJson($this->url('employees'), $this->payload([
            'department_id' => $this->childA->id,
        ]))->assertStatus(422)->assertJsonValidationErrors('department_id');
    }

    public function test_position_of_other_tenant_department_is_rejected_and_unknown_position_too(): void
    {
        $position = Position::create([
            'department_id' => $this->rootB->id, 'name_cyr' => 'TEST лавозим', 'name_lat' => 'TEST',
        ]);

        $this->asAdmin($this->rootA)->postJson($this->url('employees'), $this->payload(['position_id' => $position->id]))
            ->assertStatus(422)->assertJsonValidationErrors('position_id');

        $this->postJson($this->url('employees'), $this->payload(['position_id' => '00000000-0000-0000-0000-000000000000']))
            ->assertStatus(422)->assertJsonValidationErrors('position_id');
    }

    public function test_jshshir_and_passport_format_validation(): void
    {
        $base = $this->payload(['department_id' => $this->rootA->id]);
        $this->asAdmin();

        $this->postJson($this->url('employees'), $base + ['jshshir' => '1234567890123A'])
            ->assertStatus(422)->assertJsonValidationErrors('jshshir');
        $this->postJson($this->url('employees'), $base + ['passport_series' => 'ab'])
            ->assertStatus(422)->assertJsonValidationErrors('passport_series');
        $this->postJson($this->url('employees'), $base + ['passport_number' => '12345X7'])
            ->assertStatus(422)->assertJsonValidationErrors('passport_number');
    }

    public function test_work_history_end_year_before_start_year_is_rejected(): void
    {
        $this->asAdmin()->postJson($this->url('employees'), $this->payload([
            'department_id' => $this->rootA->id,
            'work_history' => [$this->workRow(['start_year' => 2015, 'end_year' => 2010])],
        ]))->assertStatus(422)->assertJsonValidationErrors('work_history.0.end_year');
    }

    public function test_duplicate_jshshir_message_is_generic(): void
    {
        $this->asAdmin()->postJson($this->url('employees'), $this->payload(['department_id' => $this->rootA->id, 'jshshir' => '22222222222222']))->assertCreated();

        $res = $this->postJson($this->url('employees'), $this->payload(['department_id' => $this->rootB->id, 'jshshir' => '22222222222222']))
            ->assertStatus(422)->assertJsonValidationErrors('jshshir');
        $this->assertStringContainsString('аллақачон мавжуд', $res->json('errors.jshshir.0'));
    }

    public function test_failed_relatives_insert_rolls_back_whole_create(): void
    {
        $this->mock(SaveRelativesAction::class, fn ($m) => $m->shouldReceive('execute')->andThrow(new \RuntimeException('boom')));
        $before = Employee::withoutTenantScope()->count();

        $this->asAdmin()->postJson($this->url('employees'), $this->payload([
            'department_id' => $this->rootA->id,
            'relatives' => [$this->relativeRow()],
        ]))->assertStatus(500);

        $this->assertSame($before, Employee::withoutTenantScope()->count());
    }
}
