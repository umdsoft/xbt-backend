<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\Department;
use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Models\IdCard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Hr\Employees\EmployeeApiTestCase;

/**
 * Guvohnoma testlari uchun asos: `local` disk soxtalashtiriladi (haqiqiy
 * employee-photos'ga tegmaydi), yozuvlar `hr` tranzaksiyasida qaytariladi.
 */
abstract class IdCardTestCase extends EmployeeApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * BelongsToTenant scope konsolda o'chiq; HTTP rejimini simulyatsiya qiladi
     * (runningInConsole=false) — tenant izolyatsiyasini tekshirish uchun.
     */
    protected function withTenantScopeActive(callable $callback): void
    {
        $prop = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $original = $prop->getValue($this->app);
        try {
            $prop->setValue($this->app, false);
            $callback();
        } finally {
            $prop->setValue($this->app, $original);
            app(\App\Domains\Hr\Support\Tenant\TenantContext::class)->reset();
        }
    }

    /** @param array<string, mixed> $attrs */
    protected function employeeWithPhoto(?Department $root = null, array $attrs = []): Employee
    {
        $root ??= $this->rootA;
        $path = 'employee-photos/'.uniqid('t_', true).'.jpg';
        Storage::disk('local')->put($path, 'fake-jpeg-bytes');

        return Employee::factory()->forTenant($root->id)->create($attrs + [
            'photo_path' => $path,
            'department_id' => $this->childA->id,
            'current_position' => 'бош мутахассис',
            'last_name_cyr' => 'Синовов',
            'first_name_cyr' => 'Тест',
            'middle_name_cyr' => 'Эдуардович',
        ]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function issueCard(Employee $employee, array $body = []): array
    {
        $response = $this->postJson($this->url("employees/{$employee->id}/id-cards"), $body);
        $response->assertCreated();

        return $response->json('card');
    }

    /** @param array<string, mixed> $override */
    protected function insertCard(Employee $employee, array $override = []): IdCard
    {
        $seq = (int) DB::connection('hr')->selectOne("SELECT nextval('employee_id_card_number_seq') AS n")->n;

        return IdCard::create($override + [
            'hokimlik_id' => $employee->hokimlik_id,
            'employee_id' => $employee->id,
            'card_number' => sprintf('XVH-%05d', $seq),
            'issued_at' => today(),
            'expires_at' => today()->addYears(3),
            'status' => IdCard::STATUS_ACTIVE,
            'verify_token' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            'snap_last_name' => 'Синовов',
            'snap_first_name' => 'Тест',
            'snap_middle_name' => 'Эдуардович',
            'snap_position' => 'бош мутахассис',
            'snap_department' => 'Кадрлар бўлими',
            'snap_organization' => 'Хоразм вилояти ҳокимлиги',
            'snap_last_name_lat' => 'Sinovov',
            'snap_first_name_lat' => 'Test',
            'snap_middle_name_lat' => 'Eduardovich',
            'snap_position_lat' => 'bosh mutaxassis',
            'snap_department_lat' => 'Kadrlar bo‘limi',
            'snap_organization_lat' => 'Xorazm viloyati hokimligi',
        ]);
    }
}
