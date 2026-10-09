<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\Letters\DraftGuard;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Letters\LetterVars;
use App\Domains\Advisor\Outreach\Services\Sending\LetterComposer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Owner decision 2026-10-09: every letter carries the investment portal link, the same English URL in every
 * language. The first letter has it after the offer list, the follow-up and the last note have a line of their own.
 */
class PortalLinkTest extends TestCase
{
    private const URL = 'https://it.digital-xorazm.uz/en/';

    /** @return iterable<string, array{string}> */
    public static function languages(): iterable
    {
        foreach (LetterTemplates::LANGUAGES as $lang) {
            yield $lang => [$lang];
        }
    }

    #[DataProvider('languages')]
    public function test_every_language_has_the_portal_line_in_each_letter(string $lang): void
    {
        $t = LetterTemplates::texts($lang);

        $this->assertSame(self::URL, LetterTemplates::PORTAL_URL);
        foreach (['portal', 'followup_portal', 'last_note_portal'] as $key) {
            $this->assertArrayHasKey($key, $t, "{$lang}: {$key}");
            $this->assertStringEndsWith(self::URL, $t[$key], "{$lang}: {$key} ends with the portal URL");
            $this->assertSame(1, substr_count($t[$key], 'https://'), "{$lang}: {$key} has one link");
        }
        $this->assertSame(
            'More about Khorezm, the IT Park benefits and how to start: https://it.digital-xorazm.uz/en/',
            LetterTemplates::texts('en')['portal'],
            'the English first-letter line is the owner\'s text',
        );
    }

    #[DataProvider('languages')]
    public function test_the_portal_line_sits_between_the_offer_and_the_call_to_action(string $lang): void
    {
        $t = LetterTemplates::texts($lang);
        [$first, $second, $third] = $this->series($lang);

        $offer = mb_strpos($first['body'], end($t['offer']));
        $portal = mb_strpos($first['body'], $t['portal']);
        $cta = mb_strpos($first['body'], $t['cta']);
        $this->assertNotFalse($portal);
        $this->assertTrue($offer < $portal && $portal < $cta, "{$lang}: offer, link, call to action");

        $this->assertTrue(mb_strpos($second['body'], $t['followup_portal']) < mb_strpos($second['body'], $t['followup_cta']), "{$lang}: follow-up link before its question");
        $this->assertTrue(mb_strpos($third['body'], $t['last_note_portal']) < mb_strpos($third['body'], $t['thanks']), "{$lang}: last note link before the thanks");
    }

    #[DataProvider('languages')]
    public function test_composed_letters_carry_the_link_in_text_and_as_a_clickable_html_link(string $lang): void
    {
        config(['outreach.send.identity' => ['name' => 'Test Sender', 'title' => 'Advisor', 'organization' => 'Khorezm Regional Government', 'address' => 'Urgench']]);
        $composer = app(LetterComposer::class);

        foreach ($this->series($lang) as $i => $letter) {
            $message = new Message(['sequence_step' => $i + 1, 'language' => $lang, 'subject' => $letter['subject'], 'body' => $letter['body']]);

            $this->assertStringContainsString(self::URL, $composer->text($message, 'invest@example.test'), "{$lang} step ".($i + 1).' text');
            $this->assertStringContainsString('<a href="'.self::URL.'"', $composer->html($message, 'invest@example.test'), "{$lang} step ".($i + 1).' html link');
        }
    }

    #[DataProvider('languages')]
    public function test_the_template_link_is_not_taken_for_contact_details_in_the_signature_area(string $lang): void
    {
        config(['outreach.pipeline.approved_templates' => [$lang => LetterTemplates::fingerprint($lang)]]);

        $this->assertSame([], DraftGuard::problems($lang, $this->series($lang), 'Acme Soft'));

        $signed = $this->series($lang);
        $signed[1]['body'] = str_replace(LetterTemplates::closing($lang), "https://acme.example\n\n".LetterTemplates::closing($lang), $signed[1]['body']);
        $this->assertContains('step2:contact_details_in_signature_area', DraftGuard::problems($lang, $signed, 'Acme Soft'), 'another link there still is');
    }

    /** @return array<int, array{subject: string, body: string}> */
    private function series(string $lang): array
    {
        return LetterTemplates::series($lang, new LetterVars('Acme Soft', 'Jane Doe', 'software', LetterTemplates::fallbackHook($lang, 'Acme Soft', 'software')));
    }
}
