<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Requests\IdCards;

use Illuminate\Foundation\Http\FormRequest;

class IssueIdCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // hr.can:guvohnoma.issue route middleware
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'validity_years' => ['bail', 'nullable', 'integer', 'between:1,10'],
        ];
    }
}
