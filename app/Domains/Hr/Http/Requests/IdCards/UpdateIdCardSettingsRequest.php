<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Requests\IdCards;

use Illuminate\Foundation\Http\FormRequest;

class UpdateIdCardSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // hr.can:guvohnoma.settings route middleware
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'organization_title' => ['bail', 'nullable', 'string', 'max:255'],
            'signer_title' => ['bail', 'sometimes', 'required', 'string', 'max:100'],
            'signer_name' => ['bail', 'nullable', 'string', 'max:255'],
            'validity_years' => ['bail', 'sometimes', 'required', 'integer', 'between:1,10'],
            'logo' => ['bail', 'nullable', 'file', 'mimes:png,jpg,jpeg,svg', 'max:1024'],
            'remove_logo' => ['bail', 'nullable', 'boolean'],
        ];
    }
}
