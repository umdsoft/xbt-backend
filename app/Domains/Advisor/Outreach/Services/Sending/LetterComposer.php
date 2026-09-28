<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Sender;
use Illuminate\Support\Facades\URL;

/**
 * Builds the two bodies of an outreach letter (PLAN-send.md §7, §7a):
 *
 *   text  the approved body + sender signature + opt-out sentence and link
 *   html  the same content in the fixed, designed letterhead template
 *         (resources/views/mail/outreach/letter.blade.php)
 *
 * The signature shows only configured identity fields (SenderIdentity) plus
 * the sending address as the contact email — never a placeholder.
 *
 * The approval hash covers subject + body only. Everything else here is
 * template, so changing the template never requires re-approval.
 */
final class LetterComposer
{
    /** How far from the end of the text a signature is looked for. */
    private const SIGNATURE_LINES = 6;

    /**
     * Signed one-click unsubscribe URL for the List-Unsubscribe header (RFC 8058):
     * mail clients show it as their own "Unsubscribe" button. The letter itself
     * carries no link, only a reply-to-decline sentence (owner decision 2026-09-28).
     */
    public function unsubscribeUrl(Message $message): string
    {
        return URL::signedRoute('api.outreach.unsubscribe', ['contact' => $message->contact_id]);
    }

    /** Body + signature + the reply-to-decline sentence in the letter's language. */
    public function text(Message $message, ?string $contactEmail): string
    {
        $id = SenderIdentity::current();
        $contact = implode(' · ', array_filter([(string) $contactEmail, $id['phone'], $id['website']]));
        $signature = self::signedInText($message, $id)
            ? $contact
            : implode("\n", array_filter([$id['name'], $id['title'], $id['organization'], $id['address'], $contact]));

        return rtrim((string) $message->body)."\n\n--\n".$signature
            ."\n\n".LetterLabels::for($message->language)['reply_opt_out']."\n";
    }

    /**
     * @throws \InvalidArgumentException when subject or body is not valid UTF-8
     */
    public function html(Message $message, ?string $contactEmail): string
    {
        LetterBody::assertUtf8((string) $message->subject, 'subject');
        $id = SenderIdentity::current();

        return view('mail.outreach.letter', [
            'lang' => LetterLabels::primary($message->language),
            'labels' => LetterLabels::for($message->language),
            'subject' => (string) $message->subject,
            'preheader' => LetterBody::firstSentence((string) $message->body),
            'paragraphs' => LetterBody::paragraphs((string) $message->body),
            'identity' => $id,
            'signedInText' => self::signedInText($message, $id),
            'contactEmail' => (string) $contactEmail,
            'websiteLabel' => (string) preg_replace('~^https?://~i', '', rtrim($id['website'], '/')),
        ])->render();
    }

    /** What the recipient would see, for approvers, with the contact email of the mailbox that sent or would send it. */
    public function preview(Message $message): string
    {
        return $this->html($message, $this->previewSender($message));
    }

    /**
     * The approved text already ends with the sender's own signature (the name
     * in its last lines): the template then adds only the contact line, so the
     * letter is not signed twice and approved text never has to change.
     *
     * @param  array<string, string>  $identity
     */
    private static function signedInText(Message $message, array $identity): bool
    {
        $name = trim($identity['name'] ?? '');
        if ($name === '') {
            return false;
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $message->body) ?: [])));

        return str_contains(mb_strtolower(implode("\n", array_slice($lines, -self::SIGNATURE_LINES))), mb_strtolower($name));
    }

    private function previewSender(Message $message): ?string
    {
        $sender = $message->sender_id !== null ? Sender::query()->find($message->sender_id) : null;

        return $sender?->email ?? Sender::query()->where('active', true)->whereNull('paused_at')->orderBy('email')->value('email');
    }
}
