<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Services\Inbox\InboundMail;
use Tests\TestCase;

/**
 * Opt-out detection around OUR unsubscribe URL (InboundMail). Unsubscribing is
 * one-way, so both mistakes matter: missing a real opt-out (compliance) and
 * reading a quoted letter as one (a lost lead, permanently).
 */
class OptOutDetectionTest extends TestCase
{
    private const URL = 'https://app.digital-xorazm.uz/api/outreach/unsubscribe/01a0e71e-49b2-73c5-872c-ea36ebe676b2'
        .'?signature=585b5faff8149cde3212cf34d056dfe600d2d644f74cd24a81272b64f1f3dd3c';

    private function kind(string $body): string
    {
        $raw = "From: Jane <jane@acme.example>\r\nTo: invest@digital-xorazm.uz\r\nSubject: Re: Delivery centre in Khorezm\r\n"
            .'Message-ID: <r-'.md5($body)."@acme.example>\r\nIn-Reply-To: <abc@digital-xorazm.uz>\r\n"
            ."Content-Type: text/plain; charset=utf-8\r\n\r\n".str_replace("\n", "\r\n", $body);

        return InboundMail::parse($raw)->kind;
    }

    /** The URL hard-wrapped at $width columns, as plain-text clients do when quoting. */
    private function wrapped(string $prefix, int $width): string
    {
        return implode("\n", str_split($prefix.self::URL, $width));
    }

    public function test_an_opt_out_word_glued_to_our_url_is_still_an_opt_out(): void
    {
        $this->assertSame('unsubscribe', $this->kind('unsubscribe:'.self::URL));
        $this->assertSame('unsubscribe', $this->kind('unsubscribe'.self::URL));
        $this->assertSame('unsubscribe', $this->kind(self::URL.',unsubscribe'));
    }

    public function test_a_real_opt_out_sentence_next_to_a_quoted_url_is_an_opt_out(): void
    {
        $this->assertSame('unsubscribe', $this->kind("Please remove me from your list.\n".self::URL));
        $this->assertSame('unsubscribe', $this->kind("Bitte austragen\n\nVon: Invest Khorezm <invest@digital-xorazm.uz>\nWenn Sie nichts mehr von uns hören möchten: ".self::URL));
        $this->assertSame('unsubscribe', $this->kind(self::URL."\ndo not contact us again"));
    }

    public function test_a_hard_wrapped_quoted_url_without_opt_out_wording_is_a_reply(): void
    {
        $quote = "Thank you, we are interested. Could we talk next week?\n\n"
            ."Von: Khorezm Investment Team <invest@digital-xorazm.uz>\nGesendet: Mittwoch, 7. Oktober 2026 10:00\n\n"
            ."Dear Jane, we are inviting ...\n\n";

        foreach ([72, 76, 78] as $width) {
            $this->assertSame('reply', $this->kind($quote.$this->wrapped('If you would rather not hear from us again: ', $width)), "wrapped at {$width}");
        }
        // Broken exactly in front of "unsubscribe", indented continuation lines.
        $this->assertSame('reply', $this->kind($quote.str_replace('/outreach/', "/outreach/\n    ", self::URL)));
        // Broken inside the word.
        $this->assertSame('reply', $this->kind($quote.str_replace('unsubscribe/', "unsub\nscribe/", self::URL)));
        // The approvers' sample link (preview) as well.
        $this->assertSame('reply', $this->kind($quote.'https://app.digital-xorazm.uz/api/outreach/unsubscribe/preview'));
    }

    public function test_someone_elses_unsubscribe_link_is_not_hidden(): void
    {
        // Only our own URL shape is removed; any other link that says "unsubscribe" still counts.
        $this->assertSame('unsubscribe', $this->kind('https://lists.example.org/unsubscribe?u=1'));
    }
}
