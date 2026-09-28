<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Http\Controllers;

use App\Domains\Advisor\Outreach\Http\OutreachPresenter;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Services\Sending\LetterComposer;
use App\Domains\Advisor\Outreach\Services\Sending\SenderIdentity;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * The letter exactly as the recipient's mail client would show its HTML part,
 * for approvers (PLAN-send.md §7a). Scoped like the lead itself: viloyat sees
 * every letter, a tuman advisor only letters of leads it owns (others: 404).
 *
 * The response is a standalone HTML document. It carries no script and all
 * letter text is escaped; the CSP below is a second fence (no scripts, no
 * remote loads, sandboxed) in case the page is opened directly.
 */
class LetterPreviewController extends OutreachController
{
    private const HEADERS = [
        'Content-Type' => 'text/html; charset=UTF-8',
        // The advisor SPA embeds the preview in an iframe from the same origin; nobody else may frame it.
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'; sandbox allow-popups allow-popups-to-escape-sandbox",
        'X-Frame-Options' => 'SAMEORIGIN',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control' => 'no-store, private',
    ];

    public function __construct(
        OutreachGate $gate,
        OutreachPresenter $present,
        private readonly LetterComposer $letters,
    ) {
        parent::__construct($gate, $present);
    }

    public function show(Request $request, string $id): Response
    {
        $actor = $this->authorizeTo($request, OutreachGate::VIEW);

        $message = Str::isUuid($id)
            ? Message::query()->whereKey($id)
                ->whereHas('contact.company', fn (Builder $company) => $this->gate->scope($company, $actor))
                ->first()
            : null;

        if ($message === null) {
            throw new RuleViolation(RuleViolation::NOT_FOUND, 'Хат топилмади.');
        }

        // The letter never shows placeholders; the UI can warn from this header instead.
        return response($this->letters->preview($message), 200, self::HEADERS + [
            'X-Outreach-Identity-Missing' => implode(',', SenderIdentity::missingForLive()),
        ]);
    }
}
