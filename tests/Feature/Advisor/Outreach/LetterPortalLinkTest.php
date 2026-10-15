<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Sending\LetterComposer;

/**
 * Owner 2026-10-15: every letter carries the IT portal link
 * (https://it.digital-xorazm.uz/en/, "our presentation") — template letters,
 * letters Claude wrote and reply letters alike. The composer adds the
 * language's portal sentence before the closing line when the text lacks it.
 */
class LetterPortalLinkTest extends OutreachTestCase
{
    private function letter(string $body, string $language = 'en', int $step = 1, string $kind = 'sequence'): Message
    {
        return new Message(['body' => $body, 'subject' => 'Hello', 'language' => $language, 'sequence_step' => $step, 'letter_kind' => $kind]);
    }

    private function links(string $haystack): int
    {
        return substr_count($haystack, LetterTemplates::PORTAL_MARK);
    }

    public function test_a_letter_without_the_link_gets_the_portal_sentence_before_the_closing(): void
    {
        $composer = app(LetterComposer::class);
        $text = $composer->text($this->letter("Dear Jane,\n\nThank you for your time.\n\nKind regards,"), 'invest@invest.test');

        [$portal] = LetterTemplates::portalLines('en');
        $this->assertSame(1, $this->links($text));
        $this->assertLessThan(strpos($text, 'Kind regards,'), strpos($text, $portal), 'before the closing line');
        $this->assertGreaterThan(strpos($text, 'Thank you for your time.'), strpos($text, $portal));
        $this->assertGreaterThanOrEqual(1, $this->links($composer->html($this->letter("Dear Jane,\n\nThank you.\n\nKind regards,"), 'invest@invest.test')), 'the HTML part carries it too');
    }

    public function test_a_letter_that_has_the_link_is_left_alone(): void
    {
        $body = "Dear Jane,\n\nOur overview: https://it.digital-xorazm.uz/en/ — happy to talk.\n\nKind regards,";

        $this->assertSame(1, $this->links(app(LetterComposer::class)->text($this->letter($body), 'invest@invest.test')));
    }

    public function test_the_sentence_follows_the_language_and_the_step(): void
    {
        $composer = app(LetterComposer::class);
        [$first, $followup, $last] = LetterTemplates::portalLines('az');

        $this->assertStringContainsString($first, $composer->text($this->letter("Hörmətli Orxan,\n\nTəşəkkür edirik.\n\nHörmətlə,", 'az', 0, 'reply'), null));
        $this->assertStringContainsString($followup, $composer->text($this->letter("Salam,\n\nYenə yazırıq.\n\nHörmətlə,", 'az', 2), null));
        $this->assertStringContainsString($last, $composer->text($this->letter("Salam,\n\nSon qeyd.\n\nHörmətlə,", 'az', 3), null));

        [$en] = LetterTemplates::portalLines('en');
        $this->assertStringContainsString($en, $composer->text($this->letter("Hi,\n\nThanks.\n\nBest,", 'uz'), null), 'unknown language falls back to English');
    }

    public function test_a_text_without_a_short_closing_gets_the_sentence_at_the_end(): void
    {
        $text = app(LetterComposer::class)->text($this->letter("Dear Jane,\n\nThank you, we will be glad to talk next week about the details of the programme."), null);

        [$portal] = LetterTemplates::portalLines('en');
        $this->assertStringContainsString("details of the programme.\n\n".$portal, $text);
    }
}
