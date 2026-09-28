<?php

declare(strict_types=1);

namespace App\Domains\It\Http\Requests;

use App\Domains\It\Models\Lead;
use App\Domains\It\Support\Iso3166;
use App\Domains\It\Support\Locale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `POST /api/it/leads` payload (API-CONTRACT.md "Write"). The honeypot
 * (`website`) is checked by the controller before this request is resolved.
 */
final class StoreLeadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $country = $this->input('country');
        $email = $this->input('email');

        $this->merge(array_filter([
            'country' => is_string($country) ? strtoupper(trim($country)) : null,
            'email' => is_string($email) ? strtolower(trim($email)) : null,
        ], static fn ($v): bool => $v !== null));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'string', 'max:160'],
            'country' => ['required', 'string', 'size:2', Rule::in(Iso3166::codes())],
            'sector' => ['required', Rule::in(Lead::SECTORS)],
            'team_size' => ['required', Rule::in(Lead::TEAM_SIZES)],
            'interest' => ['required', Rule::in(Lead::INTERESTS)],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'],
            'call_request' => ['nullable', 'array:date,time_from,time_to,timezone'],
            'call_request.date' => ['required_with:call_request', 'date_format:Y-m-d', 'after_or_equal:today'],
            'call_request.time_from' => ['required_with:call_request', 'date_format:H:i'],
            'call_request.time_to' => ['required_with:call_request', 'date_format:H:i', 'after:call_request.time_from'],
            'call_request.timezone' => ['required_with:call_request', 'string', 'timezone:all'],
            'message' => ['nullable', 'string', 'max:3000'],
            'locale' => ['sometimes', Rule::in(Locale::ALL)],
            'consent' => ['required', 'accepted'],
            'turnstile_token' => ['required', 'string', 'max:2048'],
        ];
    }
}
