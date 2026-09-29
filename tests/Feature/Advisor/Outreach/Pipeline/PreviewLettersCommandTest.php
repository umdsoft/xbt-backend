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
