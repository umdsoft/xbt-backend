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
    /** Signed one-click unsubscribe URL; also used in the List-Unsubscribe header. */
    public function unsubscribeUrl(Message $message): string
    {
        return URL::signedRoute('api.outreach.unsubscribe', ['contact' => $message->contact_id]);
    }

    /**
     * Body + signature + opt-out sentence in the letter's language (English:
     * the original wording) + the unsubscribe URL (SPEC §4.3).
     */
    public function text(Message $message, string $unsubscribeUrl, ?string $contactEmail): string
    {
        $id = SenderIdentity::current();
        $contact = implode(' · ', array_filter([(string) $contactEmail, $id['phone'], $id['website']]));
        $signature = implode("\n", array_filter([$id['name'], $id['title'], $id['organization'], $id['address'], $contact]));

        return rtrim((string) $message->body)."\n\n--\n".$signature
            ."\n\n".LetterLabels::for($message->language)['text_unsubscribe'].' '.$unsubscribeUrl."\n";
    }

    /**
     * @throws \InvalidArgumentException when subject or body is not valid UTF-8
     */
    public function html(Message $message, string $unsubscribeUrl, ?string $contactEmail): string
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
            'contactEmail' => (string) $contactEmail,
            'websiteLabel' => (string) preg_replace('~^https?://~i', '', rtrim($id['website'], '/')),
            'unsubscribeUrl' => $unsubscribeUrl,
        ])->render();
    }

    /**
     * What the recipient would see, for approvers: a sample unsubscribe link
     * (unsigned, it cannot unsubscribe anyone) and the contact email of the
     * mailbox that sent or would send the letter.
     */
    public function preview(Message $message): string
    {
        return $this->html($message, route('api.outreach.unsubscribe', ['contact' => 'preview']), $this->previewSender($message));
    }

    private function previewSender(Message $message): ?string
    {
        $sender = $message->sender_id !== null ? Sender::query()->find($message->sender_id) : null;

        return $sender?->email ?? Sender::query()->where('active', true)->whereNull('paused_at')->orderBy('email')->value('email');
    }
}
