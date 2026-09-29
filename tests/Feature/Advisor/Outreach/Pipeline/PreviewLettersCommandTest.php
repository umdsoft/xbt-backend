<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use Tests\TestCase;

class PreviewLettersCommandTest extends TestCase
{
    public function test_it_prints_fingerprints_and_writes_the_preview(): void
    {
        $this->artisan('outreach:letters-preview --fingerprints')
            ->expectsOutputToContain("'en' => '".LetterTemplates::fingerprint('en')."'")
            ->assertSuccessful();

        $out = storage_path('app/test-letters-preview.html');
        $this->artisan('outreach:letters-preview', ['--out' => $out])->assertSuccessful();

        $html = (string) file_get_contents($out);
        foreach (LetterTemplates::LANGUAGES as $lang) {
            $this->assertStringContainsString('id="lang-'.$lang.'"', $html);
        }
        $this->assertStringContainsString('Acme Soft', $html);
        $this->assertStringNotContainsString('{company}', $html);
        // The heading is Uzbek, and the samples follow the AI's own rules: no offices or cities.
        $this->assertStringContainsString('AI-жумла билан (Jane Doe, software)', $html);
        $this->assertStringNotContainsString('С AI-жумла', $html);
        foreach (['Riga', 'Vilnius', 'Риге', 'Riqa', '里加', 'Baltic', 'Балтии', 'Baltık', 'Baltikum', '波罗的海'] as $place) {
            $this->assertStringNotContainsString($place, $html, $place);
        }
        $this->assertStringContainsString('Acme Soft develops payment systems and mobile banking apps for banks and fintech companies.', $html);
        $this->assertStringContainsString('Acme Soft为银行和金融科技公司开发支付系统和手机银行应用。', $html);
        @unlink($out);
    }

    public function test_it_fails_when_the_output_path_cannot_be_written(): void
    {
        $out = storage_path('app/no-such-dir-'.uniqid().'/x.html');

        $this->artisan('outreach:letters-preview', ['--out' => $out])
            ->expectsOutputToContain('Could not write')
            ->assertFailed();
    }
}
