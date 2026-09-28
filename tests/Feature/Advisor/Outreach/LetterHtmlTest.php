<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Models\SendLogEntry;
use App\Domains\Advisor\Outreach\Services\Inbox\InboundMail;
use App\Domains\Advisor\Outreach\Services\Sending\LetterBody;
use App\Domains\Advisor\Outreach\Services\Sending\LetterLabels;
use App\Domains\Advisor\Outreach\Services\Sending\SendDispatcher;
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
 * multipart/alternative next to the unchanged plain-text part, untrusted AI
 * text escaped, headers untouched, labels in the letter's language.
 */
class LetterHtmlTest extends OutreachTestCase
{
    private const IDENTITY = [
        'name' => 'Test Sender',
        'title' => 'Advisor to the Governor',
        'organization' => 'Khorezm Regional Government',
        'address' => '1 Al-Khorezmi St, Urgench',
    ];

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
            'email' => 'invest@example.test', 'mailer' => 'outreach', 'display_name' => 'Khorezm Investment Team',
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

        $email = app('mail.manager')->mailer('outreach')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $s) => $s->getOriginalMessage())->last();

        return [$m->fresh(), $email];
    }

    private function unsubscribeUrl(Message $m): string
    {
        return URL::signedRoute('api.outreach.unsubscribe', ['contact' => $m->contact_id]);
    }

    public function test_letter_is_multipart_with_the_unchanged_text_part_and_an_html_part(): void
    {
        /** @var Email $email */
        [$m, $email] = $this->sendOne(['body' => "Dear Jane,\n\nWe would like to invite you.\n\nKind regards"]);
        $url = $this->unsubscribeUrl($m);

        $this->assertStringContainsString('multipart/alternative', $email->toString());

        // The plain-text part is byte for byte the letter we sent before HTML existed.
        $this->assertSame(
            "Dear Jane,\n\nWe would like to invite you.\n\nKind regards\n\n--\n"
            ."Test Sender\nAdvisor to the Governor\nKhorezm Regional Government\n1 Al-Khorezmi St, Urgench"
            ."\n\nIf you would rather not hear from us again: {$url}\n",
            $email->getTextBody(),
        );

        $html = (string) $email->getHtmlBody();
        $this->assertStringContainsString('<p style="margin:0 0 16px 0;', $html);
        $this->assertStringContainsString('>Dear Jane,</p>', $html);
        $this->assertStringContainsString('>We would like to invite you.</p>', $html);
        $this->assertStringContainsString('max-width:600px', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<link', $html);
    }

    public function test_identity_and_unsubscribe_link_are_in_both_parts(): void
    {
        [$m, $email] = $this->sendOne();
        $url = $this->unsubscribeUrl($m);
        $html = (string) $email->getHtmlBody();

        foreach (self::IDENTITY as $line) {
            $this->assertStringContainsString(e($line), $html);
            $this->assertStringContainsString($line, (string) $email->getTextBody());
        }
        $this->assertStringContainsString('href="'.e($url).'"', $html);
        $this->assertStringContainsString($url, (string) $email->getTextBody());
        $this->assertStringContainsString(e(LetterLabels::for('en')['why']), $html);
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
        $this->assertSame('invest@example.test', $email->getFrom()[0]->getAddress());
        $this->assertSame('invest@example.test', $email->getReplyTo()[0]->getAddress());
        $this->assertSame($m->subject, $email->getSubject());
    }

    public function test_ai_written_body_is_escaped_and_bare_urls_become_safe_links(): void
    {
        $body = "Hello <b>team</b>,\n<script>alert('x')</script>\n\n"
            ."Read https://khorezm.example/it?a=1&b=2. Or (see https://x.example/Page_(one)).\n"
            .'javascript:alert(1) and https://evil.example/"onmouseover="alert(1)';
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
    }

    public function test_labels_follow_the_letter_language_with_an_english_fallback(): void
    {
        [, $german] = $this->sendOne(['language' => 'de']);
        $html = (string) $german->getHtmlBody();
        $this->assertStringContainsString('<html lang="de"', $html);
        $this->assertStringContainsString(e(LetterLabels::for('de')['unsubscribe_link']), $html);
        $this->assertStringContainsString(e(LetterLabels::for('de')['region']), $html);

        Cache::flush();
        [, $unknown] = $this->sendOne(['language' => 'pt-BR']);
        $html = (string) $unknown->getHtmlBody();
        $this->assertStringContainsString('<html lang="pt"', $html);
        $this->assertStringContainsString(e(LetterLabels::for('en')['unsubscribe_link']), $html);

        $this->assertSame('ru', LetterLabels::primary('RU_ru'));
        $this->assertSame(LetterLabels::for('tr'), LetterLabels::for('tr-TR'));
        $this->assertSame(LetterLabels::for('en'), LetterLabels::for(null));
        foreach (['en', 'de', 'tr', 'ru', 'fr'] as $lang) {
            $this->assertArrayHasKey($lang, LetterLabels::all());
        }
    }

    public function test_a_template_that_cannot_render_releases_the_letter_for_a_retry(): void
    {
        $m = $this->approved();
        View::getFinder()->setPaths([storage_path('framework/testing')]);   // letter view not found
        View::getFinder()->flush();

        $this->assertSame(['deferred' => 1], app(SendDispatcher::class)->run($this->now));

        $fresh = $m->fresh();
        $this->assertSame(Message::APPROVED, $fresh->status);
        $this->assertNull($fresh->claim_id);
        $this->assertNull($fresh->message_id_header);
        $this->assertSame(1, $fresh->send_attempts);
        $this->assertTrue(SendLogEntry::query()->where('message_id', $m->id)->where('outcome', 'deferred')->where('reason', 'render')->exists());
        $this->assertCount(0, app('mail.manager')->mailer('outreach')->getSymfonyTransport()->messages());
    }

    public function test_body_formatter_keeps_paragraphs_and_line_breaks(): void
    {
        $paragraphs = LetterBody::paragraphs("  First line\r\nsecond line\r\n\r\n\r\n  \nNext paragraph \n");

        $this->assertSame(['First line<br>'."\n".'second line', 'Next paragraph'], array_map('strval', $paragraphs));
        $this->assertSame([], LetterBody::paragraphs("\n \n"));
        $this->assertSame('Dear Jane, we are…', LetterBody::excerpt("Dear   Jane,\n\nwe are writing", 18));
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

        // A German Outlook reply quoting the whole letter without ">" markers.
        [$m, $email] = $this->sendOne(['language' => 'de']);
        $quoted = trim(html_entity_decode(strip_tags((string) $email->getHtmlBody())))."\n".$email->getTextBody();
        $raw = "From: Jane <jane@acme.example>\r\nTo: invest@example.test\r\nSubject: AW: {$m->subject}\r\n"
            ."Message-ID: <reply-1@acme.example>\r\nIn-Reply-To: <{$m->message_id_header}>\r\n"
            ."Content-Type: text/plain; charset=utf-8\r\n\r\n"
            ."Vielen Dank, wir sind interessiert.\r\n\r\nVon: Khorezm Investment Team <invest@example.test>\r\n".$quoted;

        $this->assertSame('reply', InboundMail::parse($raw)->kind);
    }
}
