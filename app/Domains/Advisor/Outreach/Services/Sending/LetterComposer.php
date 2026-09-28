<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Models\Message;
use Illuminate\Support\Facades\URL;

/**
 * Builds the two bodies of an outreach letter (PLAN-send.md §7, §7a):
 *
 *   text  the approved body + sender identity + unsubscribe link (the
 *         original plain-text letter, unchanged)
 *   html  the same content in the fixed, designed template
 *         (resources/views/mail/outreach/letter.blade.php)
 *
 * The approval hash covers subject + body only. Everything else here is
 * template, so changing the template never requires re-approval.
 */
final class LetterComposer
{
    private const IDENTITY_KEYS = ['name', 'title', 'organization', 'address'];

    /** Signed one-click unsubscribe URL; also used in the List-Unsubscribe header. */
    public function unsubscribeUrl(Message $message): string
    {
        return URL::signedRoute('api.outreach.unsubscribe', ['contact' => $message->contact_id]);
    }

    /** @return array{name: string, title: string, organization: string, address: string} */
    public function identity(): array
    {
        $configured = (array) config('outreach.send.identity');

        return array_combine(self::IDENTITY_KEYS, array_map(
            fn (string $key): string => trim((string) ($configured[$key] ?? '')),
            self::IDENTITY_KEYS,
        ));
    }

    /** Body + real sender identity + visible unsubscribe link (SPEC §4.3). */
    public function text(Message $message, string $unsubscribeUrl): string
    {
        $id = (array) config('outreach.send.identity');
        $signature = implode("\n", array_filter([$id['name'] ?? null, $id['title'] ?? null, $id['organization'] ?? null, $id['address'] ?? null]));

        return rtrim((string) $message->body)."\n\n--\n".$signature
            ."\n\nIf you would rather not hear from us again: ".$unsubscribeUrl."\n";
    }

    /** @param  array<string, string>  $identity  name/title/organization/address; empty lines are left out */
    public function html(Message $message, string $unsubscribeUrl, array $identity): string
    {
        return view('mail.outreach.letter', [
            'lang' => LetterLabels::primary($message->language),
            'labels' => LetterLabels::for($message->language),
            'subject' => (string) $message->subject,
            'preheader' => LetterBody::excerpt((string) $message->body),
            'paragraphs' => LetterBody::paragraphs((string) $message->body),
            'identity' => array_filter(array_map(fn ($v): string => trim((string) $v), $identity), fn (string $v): bool => $v !== ''),
            'unsubscribeUrl' => $unsubscribeUrl,
        ])->render();
    }

    /**
     * What the recipient would see, for approvers: a sample unsubscribe link
     * (unsigned — it cannot unsubscribe anyone) and visible placeholders for
     * sender details that are not configured yet.
     */
    public function preview(Message $message): string
    {
        $identity = $this->identity();
        foreach ($identity as $key => $value) {
            if ($value === '') {
                $identity[$key] = '[OUTREACH_SENDER_'.match ($key) {
                    'organization' => 'ORG',
                    default => strtoupper($key),
                }.' not set]';
            }
        }

        return $this->html($message, route('api.outreach.unsubscribe', ['contact' => 'preview']), $identity);
    }
}
