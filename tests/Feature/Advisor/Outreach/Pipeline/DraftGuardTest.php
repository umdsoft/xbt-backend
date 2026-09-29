<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Services\Letters\DraftGuard;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Letters\LetterVars;
use Tests\TestCase;

/** Spec 2026-09-29 §6.4: the composed series is checked before SeriesService sees it. */
class DraftGuardTest extends TestCase
{
    private function series(string $lang = 'en'): array
    {
        return LetterTemplates::series($lang, new LetterVars('Acme Soft', 'Jane Doe', 'software', LetterTemplates::fallbackHook($lang, 'Acme Soft', 'software')));
    }

    public function test_a_clean_series_in_an_approved_language_passes(): void
    {
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')]]);

        $this->assertSame([], DraftGuard::problems('en', $this->series(), 'Acme Soft'));
    }

    public function test_it_refuses_unapproved_languages_and_broken_letters(): void
    {
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')]]);
        $series = $this->series();

        $this->assertContains('template_not_approved', DraftGuard::problems('ru', $this->series('ru'), 'Acme Soft'));
        $this->assertContains('not_three_steps', DraftGuard::problems('en', array_slice($series, 0, 2), 'Acme Soft'));

        $broken = $series;
        $broken[1]['body'] .= "\n\n{company}";
        $this->assertContains('step2:placeholder_left', DraftGuard::problems('en', $broken, 'Acme Soft'));
        $this->assertContains('step2:closing_missing', DraftGuard::problems('en', $broken, 'Acme Soft'));

        $signed = $series;
        $signed[2]['body'] = str_replace('Best regards,', "Mail me at umid@example.com\n\nBest regards,", $signed[2]['body']);
        $this->assertContains('step3:contact_details_in_signature_area', DraftGuard::problems('en', $signed, 'Acme Soft'));

        $this->assertContains('step1:subject_without_company', DraftGuard::problems('en', $series, 'Other Co'));
    }

    public function test_empty_company_is_a_problem(): void
    {
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')]]);

        $problems = DraftGuard::problems('en', $this->series(), '');

        $this->assertContains('company_empty', $problems);
        $this->assertSame(1, count(array_filter($problems, static fn (string $p): bool => $p === 'company_empty')));
        $this->assertNotContains('step1:subject_without_company', $problems);
        $this->assertNotContains('step2:subject_without_company', $problems);
        $this->assertNotContains('step3:subject_without_company', $problems);
    }
}
