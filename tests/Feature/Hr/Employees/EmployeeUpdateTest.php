<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\Employees;

use App\Domains\Hr\Actions\Relatives\SaveRelativesAction;
use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Models\WorkHistory;

class EmployeeUpdateTest extends EmployeeApiTestCase
{
    private function seeded(): Employee
    {
        $e = $this->employeeIn($this->rootA);
        $e->workHistory()->create($this->workRow(['organization_full' => 'Эски ташкилот', 'sort_order' => 0]));
        $e->relatives()->create([
            'relationship_type' => 'Онаси', 'full_name_cyr' => 'Каримова Мунира Азимовна', 'birth_year' => 1962,
            'birth_place' => 'Хива шаҳри', 'is_deceased' => false, 'workplace_and_position' => 'Нафақада',
            'residence_full' => 'Хива шаҳри',
        ]);

        return $e;
    }

    public function test_atomic_update_replaces_both_lists(): void
    {
        $e = $this->seeded();

        $this->asAdmin($this->rootA)->multipartUpdate($e, $this->payload([
            'last_name_cyr' => 'Янгиев',
            'work_history_present' => 1,
            'work_history' => [$this->workRow(['organization_full' => 'Янги ташкилот']), $this->workRow(['start_year' => 2016, 'end_year' => null])],
            'relatives_present' => 1,
            'relatives' => [$this->relativeRow()],
        ]))->assertOk();

        $e->refresh();
        $this->assertSame('Янгиев', $e->last_name_cyr);
        $this->assertSame(['Янги ташкилот', 'Хоразм вилояти ҳокимлиги'], $e->workHistory()->pluck('organization_full')->all());
        $this->assertSame(['Отаси'], $e->relatives()->pluck('relationship_type')->all());
    }

    public function test_present_flag_with_zero_rows_clears_lists(): void
    {
        $e = $this->seeded();

        $this->asAdmin($this->rootA)->multipartUpdate($e, $this->payload([
            'work_history_present' => 1,
            'relatives_present' => 1,
        ]))->assertOk();

        $this->assertSame(0, $e->workHistory()->count());
        $this->assertSame(0, $e->relatives()->count());
    }

    public function test_absent_flag_leaves_lists_untouched_even_if_rows_sent(): void
    {
        $e = $this->seeded();

        $this->asAdmin($this->rootA)->multipartUpdate($e, $this->payload([
            'work_history' => [$this->workRow(['organization_full' => 'Игнор'])],
        ]))->assertOk();

        $this->assertSame(['Эски ташкилот'], $e->workHistory()->pluck('organization_full')->all());
        $this->assertSame(1, $e->relatives()->count());
    }

    public function test_update_rejects_department_of_other_tenant(): void
    {
        $e = $this->seeded();

        // Tenant kontekstisiz (global admin) ham — xodimning o'z hokimligi mezon.
        $this->asAdmin()->multipartUpdate($e, $this->payload(['department_id' => $this->rootB->id]))
            ->assertStatus(422)->assertJsonValidationErrors('department_id');
    }

    public function test_separate_endpoints_are_transactional_and_allow_empty_array(): void
    {
        $e = $this->seeded();
        $this->asAdmin($this->rootA);

        $this->putJson($this->url("employees/{$e->id}/work-history"), ['work_history' => []])->assertOk();
        $this->putJson($this->url("employees/{$e->id}/relatives"), ['relatives' => []])->assertOk();

        $this->assertSame(0, $e->workHistory()->count());
        $this->assertSame(0, $e->relatives()->count());
    }

    public function test_failed_list_save_rolls_back_employee_and_old_rows(): void
    {
        $e = $this->seeded();
        $this->mock(SaveRelativesAction::class, fn ($m) => $m->shouldReceive('execute')->andThrow(new \RuntimeException('boom')));

        $this->asAdmin($this->rootA)->multipartUpdate($e, $this->payload([
            'last_name_cyr' => 'Ўзгарган',
            'work_history_present' => 1,
            'work_history' => [$this->workRow(['organization_full' => 'Янги'])],
            'relatives_present' => 1,
            'relatives' => [$this->relativeRow()],
        ]))->assertStatus(500);

        $this->assertSame('Тестов', $e->fresh()->last_name_cyr);
        $this->assertSame(['Эски ташкилот'], WorkHistory::where('employee_id', $e->id)->pluck('organization_full')->all());
        $this->assertSame(1, $e->relatives()->count());
    }

    public function test_relatives_action_failure_keeps_old_rows(): void
    {
        $e = $this->seeded();

        try {
            // 'birth_place' yo'q -> delete'dan keyin xato -> rollback
            app(SaveRelativesAction::class)->execute($e, [['relationship_type' => 'Отаси', 'full_name_cyr' => 'X', 'birth_year' => 1960]]);
            $this->fail('Xato kutilgan edi.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e2) {
            throw $e2;
        } catch (\Throwable) {
            // expected
        }

        $this->assertSame(1, $e->relatives()->count());
    }
}
