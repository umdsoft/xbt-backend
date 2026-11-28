<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Requests;

use App\Domains\Hr\Models\Employee;
use App\Domains\Hr\Services\ValidationRulesService;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(\App\Domains\Hr\Support\HrAccess::class)->can('kadrlar.update') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Route-model binding'да {employee} — Employee модели; акс ҳолда хом id.
        $route = $this->route('employee');
        $employeeId = $route instanceof Employee ? $route->getKey() : (string) $route;

        $service = app(ValidationRulesService::class);
        $rules = $service->employeeRules($employeeId);

        // Атомар таҳрир: рўйхатлар фақат `*_present=1` флаги билан алмаштирилади
        // (multipart бўш массив юбора олмайди). Флаг йўқ бўлса — рўйхат тегилмайди.
        $rules['work_history_present'] = ['nullable', 'boolean'];
        $rules['relatives_present'] = ['nullable', 'boolean'];

        if ($this->boolean('work_history_present')) {
            $rules['work_history'] = ['nullable', 'array'];
            foreach ($service->workHistoryItemRules() as $field => $itemRule) {
                $rules["work_history.*.{$field}"] = $itemRule;
            }
        }

        if ($this->boolean('relatives_present')) {
            $rules['relatives'] = ['nullable', 'array'];
            foreach ($service->relativesItemRules() as $field => $itemRule) {
                $rules["relatives.*.{$field}"] = $itemRule;
            }
        }

        return $rules;
    }
}
