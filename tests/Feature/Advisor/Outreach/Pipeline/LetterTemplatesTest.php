<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Letters\LetterVars;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Spec 2026-09-29 §6.1–§6.2: fixed, approved letter texts in six languages. */
class LetterTemplatesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function languagesAndIndustries(): iterable
    {
        foreach (LetterTemplates::LANGUAGES as $lang) {
            foreach (LetterTemplates::INDUSTRIES as $industry) {
                yield "{$lang}/{$industry}" => [$lang, $industry];
            }
        }
    }

    #[DataProvider('languagesAndIndustries')]
    public function test_every_language_and_industry_renders_a_complete_series(string $lang, string $industry): void
    {
        $hook = LetterTemplates::fallbackHook($lang, 'Acme Soft', $industry);
        $series = LetterTemplates::series($lang, new LetterVars('Acme Soft', 'Jane Doe', $industry, $hook));

        $this->assertCount(3, $series);
        foreach ($series as $letter) {
            $this->assertStringContainsString('Acme Soft', $letter['subject']);
            $this->assertDoesNotMatchRegularExpression('/[{}]/u', $letter['subject'].$letter['body']);
            $this->assertStringEndsWith(LetterTemplates::closing($lang), $letter['body']);
            $this->assertStringContainsString('Jane Doe', $letter['body']);
        }
        $this->assertStringStartsWith('Re: ', $series[1]['subject']);
        $this->assertSame($series[1]['subject'], $series[2]['subject']);
        foreach (['7[.,]5', '12', '20'] as $fact) {
            $this->assertMatchesRegularExpression('/'.$fact.'/u', $series[0]['body'], "{$lang}: offer fact {$fact}");
        }
    }

    public function test_every_language_file_has_the_shape_of_english(): void
    {
        $en = LetterTemplates::texts('en');
        foreach (LetterTemplates::LANGUAGES as $lang) {
            $t = LetterTemplates::texts($lang);
            $this->assertSame(array_keys($en), array_keys($t), $lang);
            $this->assertSame(LetterTemplates::INDUSTRIES, array_keys($t['industries']), $lang);
            foreach ($t['industries'] as $key => $fields) {
                $this->assertSame(['invitation', 'subject', 'phrase'], array_keys($fields), "{$lang}/{$key}");
            }
            $this->assertCount(3, $t['offer'], $lang);
            $this->assertSame(['engineering', 'operations'], array_keys($t['angles']), $lang);
        }
    }

    public function test_only_documented_placeholders_are_used(): void
    {
        foreach (LetterTemplates::LANGUAGES as $lang) {
            $texts = LetterTemplates::texts($lang);
            array_walk_recursive($texts, function (string $text) use ($lang): void {
                preg_match_all('/\{[a-z_]+\}/', $text, $m);
                $this->assertSame([], array_diff($m[0], ['{name}', '{company}', '{invitation}', '{phrase}']), $lang.': '.$text);
            });
        }
    }

    public function test_person_names_and_team_greetings(): void
    {
        $this->assertNull(LetterTemplates::personName('Sales Team', 'Acme'));
        $this->assertNull(LetterTemplates::personName('info@acme.com', 'Acme'));
        $this->assertNull(LetterTemplates::personName('Acme', 'Acme'));
        $this->assertNull(LetterTemplates::personName('', 'Acme'));
        $this->assertNull(LetterTemplates::personName(null, 'Acme'));
        $this->assertSame('Jane Doe', LetterTemplates::personName("  Jane \n Doe ", 'Acme'));
        $this->assertSame('Dear Acme team,', LetterTemplates::greeting('en', null, 'Acme'));
        $this->assertSame('Sayın Acme ekibi,', LetterTemplates::greeting('tr', null, 'Acme'));
        $this->assertSame('Здравствуйте, Jane Doe!', LetterTemplates::greeting('ru', 'Jane Doe', 'Acme'));
    }

    public function test_hooks_are_cleaned_and_zh_joins_without_a_space(): void
    {
        $en = LetterTemplates::series('en', new LetterVars('Acme', null, 'software', "Acme {builds}\n apps for banks."));
        $this->assertStringContainsString('Acme builds apps for banks. That is why', $en[0]['body']);

        $zh = LetterTemplates::series('zh', new LetterVars('FunPlus', null, 'gamedev', 'FunPlus 开发和发行多款移动游戏。'));
        $this->assertStringContainsString('FunPlus 开发和发行多款移动游戏。因此', $zh[0]['body']);
    }

    public function test_unknown_industries_use_the_general_texts(): void
    {
        $this->assertSame('other', LetterTemplates::industryKey('crypto'));
        $this->assertSame('other', LetterTemplates::industryKey(null));
        $this->assertSame('operations', LetterTemplates::track('bpo_kpo'));
        $this->assertSame('engineering', LetterTemplates::track('gamedev'));
    }

    public function test_approval_is_tied_to_the_exact_text(): void
    {
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en'), 'ru' => 'stale']]);

        $this->assertTrue(LetterTemplates::isApproved('en'));
        $this->assertFalse(LetterTemplates::isApproved('ru'));
        $this->assertFalse(LetterTemplates::isApproved('xx'));
        $this->assertSame(['en'], LetterTemplates::approvedLanguages());
    }

    public function test_committed_approvals_still_match_the_texts(): void
    {
        $approved = (array) config('outreach.pipeline.approved_templates');
        $this->assertIsArray(config('outreach.pipeline.approved_templates'), 'outreach.pipeline.approved_templates must be a list of lang => sha256.');
        foreach ($approved as $lang => $fingerprint) {
            $this->assertSame($fingerprint, LetterTemplates::fingerprint($lang),
                "Letter texts for {$lang} changed after the owner approved them: get a new approval and update config/outreach.php.");
        }
    }
}
