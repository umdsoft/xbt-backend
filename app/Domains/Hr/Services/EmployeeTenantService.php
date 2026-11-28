<?php

declare(strict_types=1);

namespace App\Domains\Hr\Services;

use App\Domains\Hr\Models\Department;
use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Models\Position;
use App\Domains\Hr\Support\Tenant\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Ходим учун tenant (ҳокимлик) ни аниқлаш ва department/position'ни
 * tenant дарахтига тегишлилигини текшириш.
 */
class EmployeeTenantService
{
    public function __construct(private readonly TenantContext $context)
    {
    }

    /**
     * Яратиш учун hokimlik_id ни аниқлайди. Ҳеч қачон NULL қайтармайди.
     *
     * @throws ValidationException
     */
    public function resolveForCreate(?string $departmentId): string
    {
        $this->assertTenantResolvable();

        $tenantId = $this->context->id();
        $departmentRoot = $departmentId !== null && $departmentId !== ''
            ? $this->rootIdOfDepartment($departmentId)
            : null;

        if ($departmentRoot !== null && $tenantId !== null && $departmentRoot !== $tenantId) {
            throw ValidationException::withMessages([
                'department_id' => ['Танланган бўлим жорий ҳокимликка тегишли эмас.'],
            ]);
        }

        $resolved = $departmentRoot ?? $tenantId;
        if ($resolved === null) {
            throw ValidationException::withMessages([
                'department_id' => ['Ҳокимликни аниқлаб бўлмади: бўлимни танланг ёки ҳокимликни танланг.'],
            ]);
        }

        return $resolved;
    }

    /**
     * Рухсат этилган tenant: жорий контекст, акс ҳолда (янгилашда) ходимнинг ўз ҳокимлиги.
     */
    public function allowedTenant(?string $employeeId = null): ?string
    {
        $this->assertTenantResolvable();

        if ($this->context->id() !== null) {
            return $this->context->id();
        }

        if ($employeeId === null) {
            return null;
        }

        return Employee::withoutTenantScope()->withTrashed()->whereKey($employeeId)->value('hokimlik_id');
    }

    /** Бўлим мавжудлиги ва tenant дарахтига тегишлилиги хатоси (null — ҳаммаси соз). */
    public function departmentError(string $departmentId, ?string $employeeId = null): ?string
    {
        $root = $this->rootIdOfDepartment($departmentId);
        if ($root === null) {
            return 'Танланган бўлим топилмади.';
        }

        $tenant = $this->allowedTenant($employeeId);
        if ($tenant !== null && $root !== $tenant) {
            return 'Танланган бўлим жорий ҳокимликка тегишли эмас.';
        }

        return null;
    }

    /** Лавозим мавжудлиги ва (бўлими бўлса) tenant дарахтига тегишлилиги хатоси. */
    public function positionError(string $positionId, ?string $departmentId, ?string $employeeId = null): ?string
    {
        $position = Position::find($positionId);
        if ($position === null) {
            return 'Танланган лавозим топилмади.';
        }

        if ($position->department_id === null) {
            return null;
        }

        $positionRoot = $this->rootIdOfDepartment((string) $position->department_id);

        $tenant = $this->allowedTenant($employeeId);
        if ($tenant === null && $departmentId !== null && $departmentId !== '') {
            $tenant = $this->rootIdOfDepartment($departmentId);
        }

        if ($tenant !== null && $positionRoot !== $tenant) {
            return 'Танланган лавозим жорий ҳокимликка тегишли эмас.';
        }

        return null;
    }

    /**
     * Fail-closed: глобал бўлмаган фойдаланувчининг tenant'и NULL бўлса — рад этилади.
     *
     * @throws AuthorizationException
     */
    private function assertTenantResolvable(): void
    {
        if ($this->context->id() === null && ! $this->context->isGlobal()) {
            throw new AuthorizationException('Ҳокимлик аниқланмаган: амал рад этилди.');
        }
    }

    private function rootIdOfDepartment(string $departmentId): ?string
    {
        $department = Department::find($departmentId);

        return $department?->rootId();
    }
}
