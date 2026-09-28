<?php

declare(strict_types=1);

namespace App\Domains\It\Http\Controllers;

use App\Domains\It\Http\Requests\StoreLeadRequest;
use App\Domains\It\Services\LeadService;
use App\Domains\It\Services\TurnstileVerifier;
use App\Domains\It\Support\ClientIp;
use App\Domains\It\Support\Locale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * `POST /api/it/leads` — the contact form. Throttled by the `it-leads`
 * limiter (5/min + 20/day per IP hash, 3/day per e-mail) before this runs.
 */
final class LeadController
{
    /** Localised thank-you (Uzbek Latin with U+02BB for oʻ/gʻ). */
    public const THANK_YOU = [
        'en' => 'Thank you. We have received your request and will get back to you soon.',
        'ru' => 'Спасибо! Мы получили вашу заявку и скоро свяжемся с вами.',
        'uz' => 'Rahmat! Soʻrovingiz qabul qilindi, tez orada siz bilan bogʻlanamiz.',
    ];

    public function __construct(
        private readonly LeadService $leads,
        private readonly TurnstileVerifier $turnstile,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $locale = Locale::resolve($request->input('locale'));

        // Honeypot: bots get the normal answer, nothing is stored.
        $honeypot = $request->input('website');
        if ($honeypot !== null && $honeypot !== '') {
            Log::info('it: lead honeypot triggered; request dropped');

            return $this->accepted((string) Str::uuid(), $locale);
        }

        /** @var StoreLeadRequest $form */
        $form = app(StoreLeadRequest::class);
        $data = $form->validated();

        if (! $this->turnstile->verify((string) $data['turnstile_token'], ClientIp::of($request))) {
            return new JsonResponse([
                'message' => 'The anti-bot check failed. Please try again.',
                'errors' => ['turnstile_token' => ['The anti-bot check failed. Please try again.']],
            ], 422);
        }

        $lead = $this->leads->store($data, ClientIp::of($request));

        return $this->accepted($lead->id, $locale);
    }

    private function accepted(string $id, string $locale): JsonResponse
    {
        return new JsonResponse(['id' => $id, 'message' => self::THANK_YOU[$locale]], 201);
    }
}
