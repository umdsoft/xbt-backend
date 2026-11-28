<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\Employees;

use App\Domains\Hr\Models\Employee;

class EmployeeLifecycleTest extends EmployeeApiTestCase
{
    public function test_restore_returns_archived_employee(): void
    {
        $e = $this->employeeIn($this->rootA);
        $e->delete();
        $this->assertSoftDeleted($e);

        $this->asAdmin($this->rootA)->postJson($this->url("employees/{$e->id}/restore"))
            ->assertOk()
            ->assertJsonPath('employee.id', $e->id)
            ->assertJsonStructure(['message', 'employee']);

        $this->assertNull(Employee::withoutTenantScope()->find($e->id)->deleted_at);
    }

    public function test_restore_of_active_employee_is_409(): void
    {
        $e = $this->employeeIn($this->rootA);

        $this->asAdmin($this->rootA)->postJson($this->url("employees/{$e->id}/restore"))->assertStatus(409);
    }

    public function test_list_per_page_is_capped_at_100(): void
    {
        $this->employeeIn($this->rootA);

        $this->asAdmin($this->rootA)->getJson($this->url('employees').'&per_page=1000')
            ->assertOk()
            ->assertJsonPath('employees.per_page', 100);
    }

    public function test_list_trashed_only_returns_archived_and_default_excludes_them(): void
    {
        $active = $this->employeeIn($this->rootA);
        $archived = $this->employeeIn($this->rootA);
        $archived->delete();
        $this->asAdmin($this->rootA);

        $default = collect($this->getJson($this->url('employees'))->assertOk()->json('employees.data'))->pluck('id');
        $this->assertTrue($default->contains($active->id));
        $this->assertFalse($default->contains($archived->id));

        $only = collect($this->getJson($this->url('employees').'&trashed=only')->assertOk()->json('employees.data'))->pluck('id');
        $this->assertSame([$archived->id], $only->all());
    }

    public function test_show_resolves_soft_deleted_employee_with_deleted_at(): void
    {
        $e = $this->employeeIn($this->rootA);
        $e->delete();

        $res = $this->asAdmin($this->rootA)->getJson($this->url("employees/{$e->id}"))->assertOk();
        $this->assertNotNull($res->json('employee.deleted_at'));

    }

    public function test_malumotnoma_export_returns_docx(): void
    {
        $e = $this->employeeIn($this->rootA);
        $e->workHistory()->create($this->workRow(['sort_order' => 0]));

        $res = $this->asAdmin($this->rootA)->get($this->url("employees/{$e->id}/export/malumotnoma"));

        $res->assertOk();
        $this->assertStringContainsString(
            'officedocument.wordprocessingml.document',
            (string) $res->headers->get('content-type'),
        );
    }
}
