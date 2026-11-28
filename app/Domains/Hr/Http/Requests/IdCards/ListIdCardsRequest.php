<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Requests\IdCards;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListIdCardsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // hr.can:guvohnoma.view route middleware
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['bail', 'nullable', 'string', Rule::in(['active', 'expired', 'revoked', 'lost'])],
            'search' => ['bail', 'nullable', 'string', 'max:100'],
            'department_id' => ['bail', 'nullable', 'uuid'],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1'],
        ];
    }
}
