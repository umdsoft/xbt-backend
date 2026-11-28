<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Requests\IdCards;

use Illuminate\Foundation\Http\FormRequest;

class RenewIdCardsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // hr.can:guvohnoma.issue route middleware
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'card_ids' => ['bail', 'required', 'array', 'min:1', 'max:100'],
            'card_ids.*' => ['bail', 'uuid', 'distinct'],
        ];
    }
}
