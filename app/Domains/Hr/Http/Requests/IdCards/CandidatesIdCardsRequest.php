<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Requests\IdCards;

use Illuminate\Foundation\Http\FormRequest;

class CandidatesIdCardsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // hr.can:guvohnoma.issue route middleware
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'search' => ['bail', 'nullable', 'string', 'max:100'],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1'],
        ];
    }
}
