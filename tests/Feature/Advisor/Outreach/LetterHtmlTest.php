<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Models\SendLogEntry;
use App\Domains\Advisor\Outreach\Services\Inbox\InboundMail;
use App\Domains\Advisor\Outreach\Services\Sending\LetterBody;
use App\Domains\Advisor\Outreach\Services\Sending\LetterLabels;
use App\Domains\Advisor\Outreach\Services\Sending\LetterSender;
use App\Domains\Advisor\Outreach\Services\Sending\SendDispatcher;
use App\Domains\Advisor\Outreach\Services\Sending\SenderIdentity;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use ReflectionClassConstant;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;

/**
 * The designed HTML part of outreach letters (PLAN-send.md §7a): sent as
 * multipart/alternative next to the plain-text part, untrusted AI text
 * escaped, headers untouched, only configured identity fields, labels in the
 * letter's language, centred for webmail and Outlook.
 */
class LetterHtmlTest extends OutreachTestCase
{
    private const IDENTITY = [
        'name' => 'Test Sender',
        'title' => 'Advisor to the Governor',
        'organization' => 'Khorezm Regional Government',
        'address' => '1 Al-Khorezmi St, Urgench',
    ];

    private const SENDER = 'invest@example.test';

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-10-07 08:00:00', 'UTC');   // Wednesday, 10:00 Berlin
        Carbon::setTestNow($this->now);
        Cache::flush();

        // Only this test's mailbox and letters take part (dev DB rows are parked, rolled back).
        Sender::query()->update(['active' => false]);
        Message::query()->whereIn('status', [Message::APPROVED, Message::SENDING])->update(['status' => Message::DRAFT]);

        config([
            'mail.mailers.outreach' => ['transport' => 'array'],
            'outreach.send.mode' => 'live',
            'outreach.send.identity' => self::IDENTITY,
            'outreach.send.bounce_address' => 'bounces@invest.example.test',
            'outreach.send.spacing_min' => 0,
            'outreach.send.spacing_max' => 0,
        ]);
        $this->country('XA')->forceFill(['timezone' => 'Europe/Berlin'])->save();

        Sender::query()->create([
            'email' => self::SENDER, 'mailer' => 'outreach', 'display_name' => 'Pool label only',
            'warmup_started_on' => '2026-09-01', 'daily_cap_max' => 40,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function approved(array $message = []): Message
    {
        $c = $this->company($this->tuman(), ['tier' => 'A', 'sanctions_status' => 'clear', 'stage' => Stage::AWAITING_APPROVAL]);
        $draft = $this->draft($this->contact($c), $message + ['series_id' => (string) Str::uuid()]);
        $draft->forceFill(['status' => Message::APPROVED, 'approved_by_user_id' => $this->viloyat()->id, 'approved_at' => now()])->save();

        return $draft->fresh();
    }

    /** Send one approved letter through the real dispatcher and return what went out. */
    private function sendOne(array $message = []): array
    {
        $m = $this->approved($message);
        $this->assertSame(['sent' => 1], app(SendDispatcher::class)->run($this->now));

        return [$m->fresh(), $this->outbox()->last()];
    }

    private function outbox()
    {
        return app('mail.manager')->mailer('outreach')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $s) => $s->getOriginalMessage());
    }

    private function unsubscribeUrl(Message $m): string
    {
        return URL::signedRoute('api.outreach.unsubscribe', ['contact' => $m->contact_id]);
    }

    /** What a reader sees: tags, comments (incl. Outlook conditionals) and the hidden preheader removed. */
    private function visibleText(string $html): string
    {
        $html = (string) preg_replace('~<div style="display:none;.*?</div>~s', '', $html);

        return html_entity_decode(strip_tags($html));
    }

    public function test_letter_is_multipart_with_text_and_html_parts(): void
    {
        /** @var Email $email */
        [$m, $email] = $this->sendOne(['body' => "Dear Jane,\n\nWe would like to invite you.\n\nKind regards"]);

        $this->assertStringContainsString('multipart/alternative', $email->toString());

        // Plain text: body, signature with the contact email, then the reply-to-decline sentence (no link).
        $this->assertSame(
            // The composer adds the portal sentence before the closing (owner 2026-10-15, LetterPortalLinkTest).
            "Dear Jane,\n\nWe would like to invite you.\n\nMore about Khorezm, the IT Park benefits and how to start: https://it.digital-xorazm.uz/en/\n\nKind regards\n\n--\n"
            ."Test Sender\nAdvisor to the Governor\nKhorezm Regional Government\n1 Al-Khorezmi St, Urgench\n".self::SENDER
            ."\n\n".LetterLabels::for('en')['reply_opt_out']."\n",
            $email->getTextBody(),
        );
        // Owner decision 2026-09-28: no unsubscribe link in the letter; one-click stays in the List-Unsubscribe header.
        $this->assertStringNotContainsString($this->unsubscribeUrl($m), (string) $email->getTextBody());
        $this->assertStringNotContainsString('/outreach/unsubscribe/', (string) $email->getHtmlBody());

        $html = (string) $email->getHtmlBody();
        $this->assertStringContainsString('>Dear Jane,</p>', $html);
        $this->assertStringContainsString('>We would like to invite you.</p>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<link', $html);
        $this->assertStringNotContainsString('IT &amp; Investment', $html);
    }

    public function test_a_signature_already_in_the_text_is_not_repeated(): void
    {
        // 71 letters approved on 2026-09-28 end with the author's own signature; approving them again is not needed.
        [, $email] = $this->sendOne(['body' => "Dear Jane,\n\nWe would like to invite you.\n\nKind regards,\nTest Sender\nAdvisor to the Governor\nKhorezm Regional Government"]);
        $html = (string) $email->getHtmlBody();

        $this->assertSame(1, substr_count($this->visibleText($html), 'Test Sender'), 'name once, in the approved text');
        $this->assertSame(1, substr_count((string) $email->getTextBody(), 'Test Sender'));
        $this->assertStringNotContainsString('font-weight:bold;color:#1b2f4b;">Test Sender</div>', $html);
        $this->assertStringContainsString('<a href="mailto:'.self::SENDER.'"', $html, 'contact line stays');
        $this->assertStringContainsString(self::SENDER, (string) $email->getTextBody());
    }

    public function test_letter_is_centred_for_webmail_and_outlook(): void
    {
        [, $email] = $this->sendOne();
        $html = (string) $email->getHtmlBody();

        $this->assertStringContainsString('<center style="width:100%;', $html);
        $this->assertMatchesRegularExpression('~<table role="presentation" width="100%" align="center"~', $html);
        $this->assertMatchesRegularExpression('~<table role="presentation" width="600" align="center"[^>]*max-width:600px~', $html);
        $this->assertStringContainsString('<!--[if mso]><table role="presentation" width="600" align="center"', $html);
        $this->assertStringContainsString('<td align="center" class="xz-outer"', $html);
    }

    public function test_configured_identity_renders_as_letterhead_signature_and_footer(): void
    {
        config(['outreach.send.identity' => self::IDENTITY + ['office' => 'Investment Office', 'phone' => '+998 62 224 00 00', 'website' => 'khorezm.uz']]);
        [$m, $email] = $this->sendOne();
        $html = (string) $email->getHtmlBody();
        $visible = $this->visibleText($html);

        $this->assertStringContainsString(e(LetterLabels::for('en')['country']), $html);
        $this->assertStringContainsString('font-weight:bold;color:#1b2f4b;">Test Sender</div>', $html);
        foreach ([...array_values(self::IDENTITY), 'Investment Office', '+998 62 224 00 00'] as $field) {
            $this->assertStringContainsString($field, $visible);
        }
        $this->assertStringContainsString('<a href="mailto:'.self::SENDER.'"', $html);
        $this->assertStringContainsString('<a href="https://khorezm.uz" style="color:#1a4f8b;text-decoration:none;">khorezm.uz</a>', $html);
        $this->assertStringContainsString('Khorezm Regional Government · 1 Al-Khorezmi St, Urgench', $visible);
        $this->assertStringContainsString(e(LetterLabels::for('en')['reply_opt_out']), $html);
        $this->assertStringContainsString(e(LetterLabels::for('en')['why']), $html);

        $this->assertSame('Test Sender', $email->getFrom()[0]->getName(), 'From shows the configured person');
    }

    public function test_missing_identity_fields_are_left_out_never_replaced_by_placeholders(): void
    {
        config(['outreach.send.mode' => 'test', 'outreach.send.test_recipient' => 'qa@example.test', 'outreach.send.identity' => ['name' => '', 'title' => null]]);
        [, $email] = $this->sendOne();
        $html = (string) $email->getHtmlBody();
        $visible = $this->visibleText($html);

        foreach (['Placeholder', 'TBD', 'not set', 'OUTREACH_', '[', ']'] as $artefact) {
            $this->assertStringNotContainsString($artefact, $visible, $artefact);
        }
        $this->assertStringNotContainsString('font-weight:bold', $html, 'no empty name line');
        $this->assertStringContainsString(SenderIdentity::DEFAULT_ORGANIZATION, $visible);
        $this->assertStringContainsString(SenderIdentity::DEFAULT_ADDRESS, $visible);
        $this->assertStringNotContainsString("\n\n\n", (string) $email->getTextBody());
        $this->assertStringContainsString("--\nKhorezm Regional Government\nUrgench, Khorezm Region, Uzbekistan\n".self::SENDER."\n\n", (string) $email->getTextBody());
        $this->assertSame(SenderIdentity::DEFAULT_ORGANIZATION, $email->getFrom()[0]->getName(), 'From falls back to the organization');
        $this->assertSame(['OUTREACH_SENDER_NAME', 'OUTREACH_SENDER_TITLE'], SenderIdentity::missingForLive());
    }

    public function test_existing_headers_are_kept(): void
    {
        [$m, $email] = $this->sendOne();
        $headers = $email->getHeaders();

        $this->assertSame('<'.$this->unsubscribeUrl($m).'>', $headers->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')->getBodyAsString());
        $this->assertSame('<'.$m->message_id_header.'>', $headers->get('Message-ID')->getBodyAsString());
        $this->assertStringEndsWith('@example.test', $m->message_id_header, 'Message-ID uses the sender domain');
        $this->assertSame('bounces@invest.example.test', $email->getReturnPath()->getAddress());
        $this->assertSame(self::SENDER, $email->getFrom()[0]->getAddress());
        $this->assertSame(self::SENDER, $email->getReplyTo()[0]->getAddress());
        $this->assertSame($m->subject, $email->getSubject());
    }

    public function test_ai_written_body_is_escaped_and_bare_urls_become_safe_links(): void
    {
        $body = "Hello <b>team</b>,\n<script>alert('x')</script>\n\n"
            ."Read https://khorezm.example/it?a=1&b=2. Or (see https://x.example/Page_(one)).\n"
            .'javascript:alert(1) and https://evil.example/"onmouseover="alert(1)'."\n"
            .'Login at https://looks-legit.gov.uz@evil.example/x now';
        [, $email] = $this->sendOne(['body' => $body]);
        $html = (string) $email->getHtmlBody();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>team</b>', $html);
        $this->assertStringContainsString('Hello &lt;b&gt;team&lt;/b&gt;,<br>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;x&#039;)&lt;/script&gt;', $html);

        // Link without the sentence's full stop; & escaped inside the attribute.
        $this->assertStringContainsString('<a href="https://khorezm.example/it?a=1&amp;b=2" ', $html);
        $this->assertStringContainsString('>https://khorezm.example/it?a=1&amp;b=2</a>.', $html);
        // Balanced parentheses stay in the URL, the closing one of the sentence does not.
        $this->assertStringContainsString('<a href="https://x.example/Page_(one)" ', $html);
        $this->assertStringContainsString('</a>).', $html);
        // No other scheme is linked; a quote cannot break out of the attribute.
        $this->assertStringNotContainsString('href="javascript', $html);
        $this->assertStringContainsString('<a href="https://evil.example/" ', $html);
        $this->assertStringContainsString('&quot;onmouseover=&quot;alert(1)', $html);
        $this->assertStringNotContainsString('" onmouseover', $html);
        // Userinfo in the authority (a disguised host) stays plain text.
        $this->assertStringNotContainsString('href="https://looks-legit', $html);
        $this->assertStringContainsString('Login at https://looks-legit.gov.uz@evil.example/x now', $html);
    }

    public function test_labels_follow_the_letter_language_with_an_english_fallback(): void
    {
        [, $german] = $this->sendOne(['language' => 'de']);
        $html = (string) $german->getHtmlBody();
        $this->assertStringContainsString('<html lang="de"', $html);
        $this->assertStringContainsString(e(LetterLabels::for('de')['reply_opt_out']), $html);
        $this->assertStringContainsString(e(LetterLabels::for('de')['country']), $html);
        // The plain-text reply-to-decline sentence is localized as well.
        $this->assertStringEndsWith(LetterLabels::for('de')['reply_opt_out']."\n", (string) $german->getTextBody());

        Cache::flush();
        [, $unknown] = $this->sendOne(['language' => 'pt-BR']);
        $html = (string) $unknown->getHtmlBody();
        $this->assertStringContainsString('<html lang="pt"', $html);
        $this->assertStringContainsString(e(LetterLabels::for('en')['reply_opt_out']), $html);
        $this->assertStringEndsWith(LetterLabels::for('en')['reply_opt_out']."\n", (string) $unknown->getTextBody());

        $this->assertSame('ru', LetterLabels::primary('RU_ru'));
        $this->assertSame(LetterLabels::for('tr'), LetterLabels::for('tr-TR'));
        $this->assertSame(LetterLabels::for('en'), LetterLabels::for(null));
        foreach (['en', 'de', 'tr', 'ru', 'fr'] as $lang) {
            $this->assertArrayHasKey($lang, LetterLabels::all());
        }
    }

    public function test_the_preheader_is_the_first_sentence_after_the_salutation(): void
    {
        [, $email] = $this->sendOne(['body' => "Dear Ms. Keller,\n\nI am writing on behalf of the Khorezm Regional Government in Uzbekistan. We invite you.\n\nKind regards"]);

        $this->assertStringContainsString('mso-hide:all;font-size:1px;line-height:1px;">I am writing on behalf of the Khorezm Regional Government in Uzbekistan.</div>', (string) $email->getHtmlBody());
        $this->assertSame('Thanks to Mr. Smith and e.g. others, we are here.', LetterBody::firstSentence('Thanks to Mr. Smith and e.g. others, we are here. More.'));
        $this->assertSame('we are writing', LetterBody::firstSentence("Dear   Jane,\n\nwe are writing"));
        $this->assertSame('abcdefghi…', LetterBody::firstSentence(str_repeat('abcdefghij', 5), 10));
    }

    public function test_a_template_that_cannot_render_releases_the_letter_for_a_retry(): void
    {
        $m = $this->approved();
        View::getFinder()->setPaths([storage_path('framework/testing')]);   // letter view not found
        View::getFinder()->flush();

        $this->assertSame(['deferred' => 1], app(SendDispatcher::class)->run($this->now));

        $this->assertReleasedForRetry($m);
    }

    public function test_a_body_that_is_not_utf8_is_never_sent_with_text_dropped(): void
    {
        $this->assertThrows(fn () => LetterBody::paragraphs("Dear Jane,\n\xC3\x28 broken"), \InvalidArgumentException::class, 'not valid UTF-8');

        // PostgreSQL refuses such bytes, so put them on the loaded model only (not dirty, never saved).
        $m = $this->approved();
        Message::query()->whereKey($m->id)->update(['status' => Message::SENDING, 'claim_id' => (string) Str::uuid()]);
        $loaded = Message::query()->with('contact')->findOrFail($m->id);
        $loaded->setRawAttributes(['body' => "Dear Jane,\n\xC3\x28 broken"] + $loaded->getAttributes(), true);

        $outcome = app(LetterSender::class)->deliver($loaded, Sender::query()->where('email', self::SENDER)->firstOrFail(), $this->now);

        $this->assertSame(LetterSender::DEFERRED, $outcome);
        $this->assertReleasedForRetry($m);
    }

    private function assertReleasedForRetry(Message $m): void
    {
        $fresh = $m->fresh();
        $this->assertSame(Message::APPROVED, $fresh->status);
        $this->assertNull($fresh->claim_id);
        $this->assertNull($fresh->message_id_header);
        $this->assertSame(1, $fresh->send_attempts);
        $this->assertTrue(SendLogEntry::query()->where('message_id', $m->id)->where('outcome', 'deferred')->where('reason', 'render')->exists());
        $this->assertCount(0, $this->outbox());
    }

    public function test_body_formatter_keeps_paragraphs_and_line_breaks(): void
    {
        $paragraphs = LetterBody::paragraphs("  First line\r\nsecond line\r\n\r\n\r\n  \nNext paragraph \n");

        $this->assertSame(['First line<br>'."\n".'second line', 'Next paragraph'], array_map('strval', $paragraphs));
        $this->assertSame([], LetterBody::paragraphs("\n \n"));
    }

    public function test_no_footer_label_reads_as_an_opt_out_and_a_quoted_letter_is_still_a_reply(): void
    {
        $phrases = (new ReflectionClassConstant(InboundMail::class, 'UNSUBSCRIBE_PHRASES'))->getValue();
        foreach (LetterLabels::all() as $lang => $labels) {
            foreach ($labels as $key => $label) {
                foreach ($phrases as $phrase) {
                    $this->assertStringNotContainsString($phrase, mb_strtolower($label), "{$lang}.{$key}");
                }
            }
        }

        // Replies in each language quoting the whole letter (HTML as text + the text part) without ">" markers.
        foreach (['en' => 'From', 'de' => 'Von', 'fr' => 'De', 'tr' => 'Kimden', 'ru' => 'От', 'zh' => '发件人'] as $lang => $header) {
            Cache::flush();
            [$m, $email] = $this->sendOne(['language' => $lang]);
            $quoted = trim($this->visibleText((string) $email->getHtmlBody()))."\n".$email->getTextBody();
            $raw = "From: Jane <jane@acme.example>\r\nTo: ".self::SENDER."\r\nSubject: AW: {$m->subject}\r\n"
                ."Message-ID: <reply-{$lang}@acme.example>\r\nIn-Reply-To: <{$m->message_id_header}>\r\n"
                ."Content-Type: text/plain; charset=utf-8\r\n\r\n"
                ."Thank you, we are interested.\r\n\r\n{$header}: Khorezm Regional Government <".self::SENDER.">\r\n".$quoted;

            $this->assertSame('reply', InboundMail::parse($raw)->kind, $lang);
        }
    }
}
