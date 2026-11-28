<?php

declare(strict_types=1);

namespace Database\Factories\Hr;

use App\Domains\Hr\Models\District;
use App\Domains\Hr\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Faqat testlar uchun. `hokimlik_id` ni chaqiruvchi o'zi beradi: ->forTenant($id).
 * Region/district — mavjud master spravochnikdan olinadi (seed talab qilinadi).
 *
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    public function definition(): array
    {
        $district = District::query()->firstOrFail();

        return [
            'last_name_cyr' => 'Тестов',
            'first_name_cyr' => 'Тест',
            'middle_name_cyr' => 'Тестович',
            'current_position' => 'Мутахассис',
            'birth_date' => '1990-01-01',
            'birth_region_id' => $district->region_id,
            'birth_district_id' => $district->id,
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
        ];
    }

    public function forTenant(string $hokimlikId): static
    {
        return $this->state(fn () => ['hokimlik_id' => $hokimlikId]);
    }
}
