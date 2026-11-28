<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Requests\IdCards;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RevokeIdCardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // hr.can:guvohnoma.revoke route middleware
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['bail', 'required', 'string', Rule::in(['revoked', 'lost'])],
            'reason' => ['bail', 'required', 'string', 'max:500'],
        ];
    }
}
