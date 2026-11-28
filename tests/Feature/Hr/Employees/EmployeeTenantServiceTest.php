<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\Employees;

use App\Domains\Hr\Services\EmployeeTenantService;
use App\Domains\Hr\Support\Tenant\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;

class EmployeeTenantServiceTest extends EmployeeApiTestCase
{
    private function service(?string $tenantId, bool $isGlobal): EmployeeTenantService
    {
        $context = new TenantContext;
        $context->set($tenantId, $isGlobal);

        return new EmployeeTenantService($context);
    }

    public function test_non_global_user_without_tenant_is_denied_on_create(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->service(null, false)->resolveForCreate($this->childA->id);
    }

    public function test_non_global_user_without_tenant_is_denied_on_update_checks(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->service(null, false)->departmentError($this->childA->id, null);
    }

    public function test_global_admin_keeps_current_behavior(): void
    {
        $this->assertSame($this->rootA->id, $this->service(null, true)->resolveForCreate($this->childA->id));
        $this->assertNull($this->service(null, true)->departmentError($this->childA->id));
    }

    public function test_tenant_user_resolves_own_tenant(): void
    {
        $this->assertSame($this->rootA->id, $this->service($this->rootA->id, false)->resolveForCreate(null));
    }
}
