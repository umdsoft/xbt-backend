<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Company;
use App\Domains\Advisor\Outreach\Models\Contact;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\Suppression;
use App\Domains\Advisor\Outreach\Services\ApprovalPlanner;
use App\Domains\Advisor\Outreach\Services\Sending\GuardDecision;
use App\Domains\Advisor\Outreach\Services\Sending\SendGuard;
use App\Domains\Advisor\Outreach\Services\SeriesService;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * SeriesService::draftFollowUp: one follow-up DRAFT that continues a series whose earlier letter really went out
 * (outreach:reconcile-undelivered, 2026-10-09). It never approves, and refuses every lead a letter may not go to.
 */
class SeriesFollowUpTest extends OutreachTestCase
{
    private const LETTER = ['subject' => 'Re: A software centre for Acme in Khorezm', 'body' => "Dear Jane Doe,\n\nI am following up on my earlier letter.\n\nBest regards,"];

    /** @return array{0: Company, 1: Contact, 2: Message} a lead in `sent` whose letter 1 went out */
    private function sentSeries(array $company = [], array $contact = []): array
    {
        $lead = $this->company($this->viloyat(), $company + ['tier' => 'A', 'sanctions_status' => 'clear', 'stage' => Stage::SENT]);
        $person = $this->contact($lead, $contact);
        $first = $this->draft($person, ['series_id' => (string) Str::uuid(), 'subject' => 'A software centre for Acme in Khorezm']);
        $first->forceFill(['status' => Message::SENT, 'sent_at' => now()->subDays(12), 'message_id_header' => Str::uuid().'@invest.test'])->save();

        return [$lead, $person, $first->fresh()];
    }

    private function cancelledStep(Message $first, int $step): Message
    {
        $old = $this->draft($first->contact, ['series_id' => $first->series_id, 'sequence_step' => $step, 'status' => Message::CANCELLED]);
        $old->forceFill(['last_error' => 'undelivered:mail_server_offline', 'sent_at' => now()->subDays(8)])->save();

        return $old;
    }

    private function refusal(callable $fn): RuleViolation
    {
        try {
            $fn();
        } catch (RuleViolation $e) {
            return $e;
        }
        $this->fail('Expected a refusal.');
    }

    public function test_a_follow_up_draft_continues_the_series_next_to_its_cancelled_copy(): void
    {
        [$lead, , $first] = $this->sentSeries();
        $old = $this->cancelledStep($first, 2);
        $due = Carbon::parse('2026-10-20 09:00:00', 'UTC');

        $draft = app(SeriesService::class)->draftFollowUp(Actor::system(), $first, self::LETTER, $due, 'reconcile');

        $this->assertSame($first->series_id, $draft->series_id);
        $this->assertSame(2, $draft->sequence_step);
        $this->assertSame(Message::DRAFT, $draft->status);
        $this->assertNull($draft->approved_at);
        $this->assertNull($draft->approved_by_user_id);
        $this->assertSame('local_ai', $draft->drafted_by);
        $this->assertSame('en', $draft->language);
        $this->assertTrue($due->equalTo($draft->scheduled_for));
        $this->assertSame(Message::CANCELLED, $old->fresh()->status, 'the cancelled copy stays as history');

        $audit = AuditEntry::query()->where('action', 'series.follow_up_drafted')->where('entity_id', $lead->id)->sole();
        $this->assertSame('system', $audit->actor);
        $this->assertSame($draft->id, $audit->payload_json['message_id']);
        $this->assertSame('reconcile', $audit->payload_json['reason']);
    }

    public function test_two_live_letters_of_one_step_are_still_refused_by_the_database(): void
    {
        [, , $first] = $this->sentSeries();
        $this->draft($first->contact, ['series_id' => $first->series_id, 'sequence_step' => 2]);

        $this->expectException(QueryException::class);
        $this->draft($first->contact, ['series_id' => $first->series_id, 'sequence_step' => 2]);
    }

    public function test_it_refuses_every_lead_a_letter_may_not_go_to(): void
    {
        $series = app(SeriesService::class);
        $blocked = $this->isolatedCountry()->code;
        config(['outreach.blocked_countries' => [$blocked]]);
        $cases = [
            'sanctions_unchecked' => $this->sentSeries(['sanctions_status' => 'unchecked']),
            'sanctions_hit' => $this->sentSeries(['sanctions_status' => 'hit']),
            'country_blocked' => $this->sentSeries(['country_code' => $blocked]),
            'lead_closed' => $this->sentSeries(['stage' => Stage::CLOSED_DECLINED]),
            'stage_not_ready' => $this->sentSeries(['stage' => Stage::REPLIED]),
            'contact_inactive' => $this->sentSeries([], ['unsubscribed_at' => now()]),
        ];
        [, $suppressed, $first] = $cases['suppressed'] = $this->sentSeries();
        Suppression::query()->create(['email' => strtolower((string) $suppressed->email), 'reason' => 'unsubscribed', 'source_message_id' => $first->id]);
        [$lead, $replied, $first] = $cases['contact_replied'] = $this->sentSeries();
        Reply::query()->create(['message_id' => $first->id, 'company_id' => $lead->id, 'contact_id' => $replied->id, 'kind' => 'reply', 'from_email' => $replied->email, 'received_at' => now()]);

        foreach ($cases as $check => [$company, , $previous]) {
            $e = $this->refusal(fn () => $series->draftFollowUp(Actor::system(), $previous, self::LETTER, null, 'reconcile'));
            $this->assertSame(RuleViolation::NOT_DRAFTABLE, $e->reason, $check);
            $this->assertSame($check, $e->context['check'], $check);
            $this->assertSame(1, Message::query()->whereIn('contact_id', $company->contacts()->select('id'))->count(), "{$check}: nothing written");
        }
    }

    public function test_a_mail_server_bounce_notice_is_not_a_reply_of_the_contact(): void
    {
        [$lead, $contact, $first] = $this->sentSeries();
        Reply::query()->create(['message_id' => $first->id, 'company_id' => $lead->id, 'contact_id' => $contact->id, 'kind' => 'bounce', 'classification' => 'bounce', 'subject' => 'Delayed Mail (still being retried)', 'from_email' => 'mailer-daemon@mail.digital-xorazm.uz', 'received_at' => now()]);

        $draft = app(SeriesService::class)->draftFollowUp(Actor::system(), $first, self::LETTER, null, 'reconcile');

        $this->assertSame(Message::DRAFT, $draft->status);
        $this->assertSame(2, (int) $draft->sequence_step);
    }

    public function test_it_refuses_a_previous_letter_that_did_not_go_out_an_open_series_and_a_fourth_step(): void
    {
        $series = app(SeriesService::class);

        [, , $first] = $this->sentSeries();
        $first->forceFill(['status' => Message::CANCELLED])->save();
        $this->assertSame('previous_not_sent', $this->refusal(fn () => $series->draftFollowUp(Actor::system(), $first->fresh(), self::LETTER, null, 'reconcile'))->context['check']);

        [, $contact, $first] = $this->sentSeries();
        $this->draft($contact, ['series_id' => $first->series_id, 'sequence_step' => 2]);
        $this->assertSame(RuleViolation::ALREADY_OPEN, $this->refusal(fn () => $series->draftFollowUp(Actor::system(), $first, self::LETTER, null, 'reconcile'))->reason);

        [, $contact, $first] = $this->sentSeries();
        $third = $this->draft($contact, ['series_id' => $first->series_id, 'sequence_step' => 3]);
        $third->forceFill(['status' => Message::SENT, 'sent_at' => now()->subDay()])->save();
        $this->assertSame('series_complete', $this->refusal(fn () => $series->draftFollowUp(Actor::system(), $third->fresh(), self::LETTER, null, 'reconcile'))->context['check']);
    }

    public function test_the_send_guard_takes_the_live_letter_of_the_previous_step(): void
    {
        [, , $first] = $this->sentSeries();
        $this->cancelledStep($first, 2);   // stored first, so an unordered lookup would find it first
        $second = $this->draft($first->contact, ['series_id' => $first->series_id, 'sequence_step' => 2]);
        $second->forceFill(['status' => Message::SENT, 'sent_at' => now()->subDay()])->save();
        $third = $this->draft($first->contact, ['series_id' => $first->series_id, 'sequence_step' => 3]);
        $third->forceFill(['status' => Message::APPROVED, 'approved_by_user_id' => $this->viloyat()->id, 'approved_at' => now()])->save();

        $decision = app(SendGuard::class)->check($third->fresh(['contact.company.country']));

        $this->assertSame(GuardDecision::SEND, $decision->action, (string) $decision->reason);
    }

    public function test_a_redrafted_follow_up_without_a_date_is_due_today_in_the_approval_plan(): void
    {
        $viloyat = $this->viloyat();
        $country = $this->isolatedCountry();
        [, , $first] = $this->sentSeries(['country_code' => $country->code]);
        $this->cancelledStep($first, 2);
        $draft = app(SeriesService::class)->draftFollowUp(Actor::system(), $first, self::LETTER, null, 'reconcile');

        $today = app(ApprovalPlanner::class)->query(Actor::ui($viloyat), ApprovalPlanner::TODAY, ['country' => $country->code], now())->pluck('id')->all();

        $this->assertSame([$draft->id], $today);
    }
}
