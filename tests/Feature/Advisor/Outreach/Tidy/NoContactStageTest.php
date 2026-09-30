<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach\Tidy;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Services\ContactService;
use App\Domains\Advisor\Outreach\Services\DedupeService;
use App\Domains\Advisor\Outreach\Services\StageMachine;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Support\Collection;
use Tests\Feature\Advisor\Outreach\OutreachTestCase;

/** Owner decision 2026-09-30: «Топилди» leads without an email are archived as closed_no_contact («Контакт йўқ»). */
class NoContactStageTest extends OutreachTestCase
{
    private const TOKEN = '00000000-0000-0000-0000-0000000000ab';

    private function move(Actor $actor, Company $company, string $to): string
    {
        return app(StageMachine::class)->move($actor, $company->id, $to)->stage;
    }

    private function refusal(callable $fn): string
    {
        try {
            $fn();
        } catch (RuleViolation $e) {
            return $e->reason;
        }
        $this->fail('Expected a RuleViolation');
    }

    /** @return Collection<int, AuditEntry> */
    private function stageAudits(Company $company): Collection
    {
        return AuditEntry::query()->where('entity', 'company')->where('entity_id', $company->id)
            ->where('action', 'company.stage_changed')->orderBy('created_at')->get();
    }

    public function test_it_is_a_closed_stage(): void
    {
        $this->assertContains(Stage::CLOSED_NO_CONTACT, Stage::CLOSED);
        $this->assertTrue(Stage::isClosed(Stage::CLOSED_NO_CONTACT));
        $this->assertContains(Stage::CLOSED_NO_CONTACT, Stage::all());
    }

    public function test_only_found_leads_are_archived_and_only_by_the_system_or_a_person(): void
    {
        $this->assertTrue(Stage::allows(Stage::FOUND, Stage::CLOSED_NO_CONTACT, Stage::VIA_SYSTEM));
        $this->assertTrue(Stage::allows(Stage::FOUND, Stage::CLOSED_NO_CONTACT, Stage::VIA_UI));
        $this->assertFalse(Stage::allows(Stage::FOUND, Stage::CLOSED_NO_CONTACT, Stage::VIA_MCP));
        foreach ([Stage::VERIFIED, Stage::SENT, Stage::CLOSED_DECLINED, Stage::BLOCKED_SANCTIONS] as $from) {
            $this->assertFalse(Stage::allows($from, Stage::CLOSED_NO_CONTACT, Stage::VIA_SYSTEM), $from);
            $this->assertFalse(Stage::allows($from, Stage::CLOSED_NO_CONTACT, Stage::VIA_UI), $from);
        }
    }

    public function test_the_one_way_back_is_to_found_by_the_system_or_a_person(): void
    {
        $this->assertTrue(Stage::allows(Stage::CLOSED_NO_CONTACT, Stage::FOUND, Stage::VIA_SYSTEM));
        $this->assertTrue(Stage::allows(Stage::CLOSED_NO_CONTACT, Stage::FOUND, Stage::VIA_UI));
        $this->assertFalse(Stage::allows(Stage::CLOSED_NO_CONTACT, Stage::FOUND, Stage::VIA_MCP));
        $this->assertSame([Stage::FOUND, Stage::BLOCKED_SANCTIONS], Stage::nextFor(Stage::CLOSED_NO_CONTACT, Stage::VIA_UI));
        $this->assertSame([Stage::BLOCKED_SANCTIONS], Stage::nextFor(Stage::CLOSED_NO_CONTACT, Stage::VIA_MCP));
        // Closed like the others: no unsubscribe move, no way into the pipeline except through found.
        $this->assertFalse(Stage::allows(Stage::CLOSED_NO_CONTACT, Stage::CLOSED_UNSUBSCRIBED, Stage::VIA_SYSTEM));
        $this->assertFalse(Stage::allows(Stage::CLOSED_NO_CONTACT, Stage::VERIFIED, Stage::VIA_UI));
    }

    public function test_a_person_archives_and_reopens_a_lead_audited(): void
    {
        $owner = $this->tuman();
        $company = $this->company($owner);

        $this->assertSame(Stage::CLOSED_NO_CONTACT, $this->move(Actor::ui($owner), $company, Stage::CLOSED_NO_CONTACT));
        $this->assertSame(Stage::FOUND, $this->move(Actor::ui($owner), $company, Stage::FOUND));

        $audits = $this->stageAudits($company);
        $this->assertSame([Stage::CLOSED_NO_CONTACT, Stage::FOUND], $audits->map(fn (AuditEntry $a) => $a->payload_json['to'])->all());
        $this->assertSame(['user', 'user'], $audits->pluck('actor')->all());
    }

    public function test_claude_can_neither_archive_nor_reopen(): void
    {
        $user = $this->viloyat();
        $mcp = Actor::mcp($user, self::TOKEN);
        $found = $this->company($user);
        $archived = $this->company($user, ['stage' => Stage::CLOSED_NO_CONTACT]);

        $this->assertSame(RuleViolation::TRANSITION_NOT_ALLOWED, $this->refusal(fn () => $this->move($mcp, $found, Stage::CLOSED_NO_CONTACT)));
        $this->assertSame(RuleViolation::TRANSITION_NOT_ALLOWED, $this->refusal(fn () => $this->move($mcp, $archived, Stage::FOUND)));
    }

    public function test_a_lead_with_a_verified_email_is_not_archived(): void
    {
        $owner = $this->viloyat();
        $company = $this->company($owner);
        $this->contact($company, ['email_status' => 'verified']);

        $this->assertSame(RuleViolation::TRANSITION_PRECONDITION, $this->refusal(fn () => $this->move(Actor::system(), $company, Stage::CLOSED_NO_CONTACT)));
        $this->assertSame(Stage::FOUND, $company->fresh()->stage);
    }

    public function test_a_lead_with_only_unverified_emails_can_be_archived(): void
    {
        $owner = $this->viloyat();
        $company = $this->company($owner);
        $this->contact($company, ['email_status' => 'catch_all']);
        $this->contact($company, ['email_status' => 'verified', 'do_not_contact' => true]);

        $this->assertSame(Stage::CLOSED_NO_CONTACT, $this->move(Actor::system(), $company, Stage::CLOSED_NO_CONTACT));
    }

    public function test_a_verified_contact_reopens_an_archived_lead_for_the_pipeline(): void
    {
        $user = $this->viloyat();
        $company = $this->company($user, ['stage' => Stage::CLOSED_NO_CONTACT]);

        app(ContactService::class)->upsert(Actor::mcp($user, self::TOKEN), [
            'company_id' => $company->id, 'full_name' => 'Jane Doe', 'role_type' => 'ceo',
            'email' => 'jane@'.$company->domain, 'email_status' => 'verified',
        ]);

        $this->assertSame(Stage::FOUND, $company->fresh()->stage);
        $reopen = $this->stageAudits($company)->last();
        $this->assertEquals(['from' => Stage::CLOSED_NO_CONTACT, 'to' => Stage::FOUND, 'reason' => 'verified_contact_added'], $reopen->payload_json);
        $this->assertSame('system', $reopen->actor);
    }

    public function test_an_unverified_or_inactive_contact_does_not_reopen(): void
    {
        $user = $this->viloyat();
        $company = $this->company($user, ['stage' => Stage::CLOSED_NO_CONTACT]);
        $contacts = app(ContactService::class);

        $contacts->upsert(Actor::ui($user), [
            'company_id' => $company->id, 'full_name' => 'Jane Doe', 'email' => 'jane@'.$company->domain, 'email_status' => 'catch_all',
        ]);
        $contacts->upsert(Actor::ui($user), [
            'company_id' => $company->id, 'full_name' => 'John Roe', 'email' => 'john@'.$company->domain,
            'email_status' => 'verified', 'do_not_contact' => true,
        ]);

        $this->assertSame(Stage::CLOSED_NO_CONTACT, $company->fresh()->stage);
        $this->assertCount(0, $this->stageAudits($company));
    }

    public function test_verifying_an_existing_contact_reopens_too(): void
    {
        $user = $this->viloyat();
        $company = $this->company($user, ['stage' => Stage::CLOSED_NO_CONTACT]);
        $contact = $this->contact($company, ['email_status' => 'unknown']);

        app(ContactService::class)->upsert(Actor::ui($user), [
            'company_id' => $company->id, 'contact_id' => $contact->id, 'email_status' => 'verified',
        ]);

        $this->assertSame(Stage::FOUND, $company->fresh()->stage);
    }

    public function test_an_archived_company_is_still_a_duplicate_for_the_hunting(): void
    {
        $user = $this->viloyat();
        $company = $this->company($user, ['stage' => Stage::CLOSED_NO_CONTACT]);

        $check = app(DedupeService::class)->check(Actor::mcp($user, self::TOKEN), 'https://www.'.$company->domain.'/', null);

        $this->assertCount(1, $check['matches']);
        $this->assertSame('domain', $check['matches'][0]['match']);
        $this->assertSame($company->id, $check['matches'][0]['company_id']);
        $this->assertSame(Stage::CLOSED_NO_CONTACT, $check['matches'][0]['stage']);
    }
}
