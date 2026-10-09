<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Pipeline;

use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Services\Letters\LetterTemplates;
use App\Domains\Advisor\Outreach\Services\Pipeline\PipelineQueries;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\Advisor\Outreach\Support\TakenBack;
use Illuminate\Support\Str;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/**
 * A lead the reconcile put back to verified (2026-10-09) holds only letters that never reached anyone: the pipeline
 * drafts it afresh. Any other letter on record still means "written to" and keeps it out.
 */
class TakenBackLettersTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['outreach.pipeline.approved_templates' => ['en' => LetterTemplates::fingerprint('en')]]);
    }

    private function lead(?string $status, ?string $lastError = null): Company
    {
        $lead = $this->company($this->viloyat(), ['stage' => Stage::VERIFIED, 'tier' => 'B', 'sanctions_status' => 'clear']);
        $lead->forceFill(['facts' => ['status' => 'no_site', 'domain' => $lead->domain]])->save();
        $contact = $this->contact($lead);
        if ($status !== null) {
            $letter = $this->draft($contact, ['series_id' => (string) Str::uuid(), 'status' => $status]);
            $letter->forceFill(['last_error' => $lastError, 'sent_at' => $status === Message::CANCELLED ? now()->subDays(5) : null])->save();
        }

        return $lead;
    }

    public function test_only_taken_back_letters_leave_a_lead_draftable(): void
    {
        $queries = app(PipelineQueries::class);
        $leads = [
            'never written' => [$this->lead(null), true],
            'undelivered' => [$this->lead(Message::CANCELLED, TakenBack::UNDELIVERED), true],
            'superseded' => [$this->lead(Message::CANCELLED, TakenBack::SUPERSEDED), true],
            'no portal link' => [$this->lead(Message::CANCELLED, TakenBack::NO_PORTAL_LINK), true],
            'cancelled otherwise' => [$this->lead(Message::CANCELLED, 'series_stopped:replied'), false],
            'rejected' => [$this->lead(Message::REJECTED), false],
            'open draft' => [$this->lead(Message::DRAFT), false],
        ];

        foreach ($leads as $name => [$lead, $draftable]) {
            $this->assertSame($draftable, $queries->toDraft()->whereKey($lead->id)->exists(), $name);
        }
    }

    public function test_the_reasons_are_the_ones_the_reconcile_writes(): void
    {
        $this->assertSame(['undelivered:mail_server_offline', 'superseded:reconcile', 'superseded:no_portal_link'], TakenBack::REASONS);
    }
}
