<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Models\SendLogEntry;
use App\Domains\Advisor\Outreach\Models\Suppression;
use App\Domains\Advisor\Outreach\Services\ApprovalService;
use App\Domains\Advisor\Outreach\Services\Inbox\InboundMail;
use App\Domains\Advisor\Outreach\Services\Inbox\InboundProcessor;
use App\Domains\Advisor\Outreach\Services\Sending\GuardDecision;
use App\Domains\Advisor\Outreach\Services\Sending\SendControl;
use App\Domains\Advisor\Outreach\Services\Sending\SendDispatcher;
use App\Domains\Advisor\Outreach\Services\Sending\SenderPool;
use App\Domains\Advisor\Outreach\Services\Sending\SendGuard;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\RuleViolation;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;

/**
 * Approving a reply letter in «Жавоблар» sends it at once, in the email thread, outside the cold-sequence caps —
 * while every hard guard still applies and a stopped sender keeps it approved for later (owner design 2026-10-13).
 */
class ReplyLetterSendTest extends OutreachTestCase
{
    use ReplyLetterFixtures;

    private const BASE = '/api/advisor/outreach';

    /** Saturday 23:00 in Berlin: outside business hours, at the weekend. */
    private Carbon $now;

    private User $approver;

    private Sender $sender;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-10-10 21:00:00', 'UTC');
        Carbon::setTestNow($this->now);
        Cache::flush();
        Sender::query()->update(['active' => false]);
        Message::query()->whereIn('status', [Message::APPROVED, Message::SENDING])->update(['status' => Message::DRAFT]);

        config([
            'mail.mailers.outreach' => ['transport' => 'array'],
            'outreach.send.mode' => 'live',
            'outreach.send.identity' => ['name' => 'Umid Testov', 'title' => 'Advisor', 'organization' => 'Khorezm Regional Government', 'address' => 'Urgench'],
            // The cold sequence is out of room: warm-up cap 1, hourly cap 1, domain cap 0.
            'outreach.send.warmup' => [1],
            'outreach.send.hourly_cap' => 1,
            'outreach.send.per_domain_daily' => 0,
        ]);
        $this->country('XA')->forceFill(['timezone' => 'Europe/Berlin'])->save();
        $this->approver = $this->viloyat();
        $this->sender = Sender::query()->create([
            'email' => 'invest'.Str::random(4).'@invest.test', 'mailer' => 'outreach', 'display_name' => 'Invest',
            'warmup_started_on' => '2026-10-10', 'daily_cap_max' => 40,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A replied lead with Claude's draft answer; its first letter already used today's warm-up and hourly room. */
    private function draftedAnswer(array $company = [], array $contact = []): Reply
    {
        $reply = $this->repliedLead($this->tuman(), $company, contact: $contact);
        $this->firstLetterOf($reply)->forceFill(['sender_id' => $this->sender->id, 'claimed_at' => $this->now->copy()->subMinutes(5)])->save();
        Message::query()->create([
            'contact_id' => $reply->contact_id, 'reply_id' => $reply->id, 'letter_kind' => 'reply', 'sequence_step' => 0,
            'language' => 'en', 'subject' => 'Re: '.self::FIRST_SUBJECT, 'body' => self::ANSWER, 'status' => Message::DRAFT,
        ])->forceFill(['drafted_by' => 'claude'])->save();

        return $reply;
    }

    private function approve(Reply $reply, ?string $subject = null, ?string $body = null, ?User $as = null, ?string $hash = null): TestResponse
    {
        $letter = $this->answerOf($reply);

        return $this->actingAs($as ?? $this->approver, 'sanctum')->postJson(self::BASE.'/replies/'.$reply->id.'/answer/approve', [
            'subject' => $subject ?? $letter->subject,
            'body' => $body ?? $letter->body,
            'body_hash' => $hash ?? $letter->body_hash,
        ]);
    }

    /** @return array<int, Email> */
    private function outbox(): array
    {
        return app('mail.manager')->mailer('outreach')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $m) => $m->getOriginalMessage())->all();
    }

    public function test_approval_sends_at_once_in_the_thread_outside_the_cold_caps(): void
    {
        $reply = $this->draftedAnswer();
        $first = $this->firstLetterOf($reply);
        $pool = app(SenderPool::class);
        $this->assertSame(1, $pool->usedOn($this->sender, $pool->day($this->now)), 'warm-up cap already reached');

        $this->approve($reply)->assertOk()
            ->assertJsonPath('outcome.status', 'sent')
            ->assertJsonPath('reply.answer.state', 'sent');

        $this->assertCount(1, $this->outbox());
        $email = $this->outbox()[0];
        $this->assertSame($this->contactOf($reply)->email, $email->getTo()[0]->getAddress());
        $this->assertSame($this->sender->email, $email->getFrom()[0]->getAddress());
        $this->assertSame('Re: '.self::FIRST_SUBJECT, $email->getSubject());
        $headers = $email->getHeaders();
        $this->assertSame('<'.$reply->imap_message_id.'>', $headers->get('In-Reply-To')->getBodyAsString());
        $references = $headers->get('References')->getBodyAsString();
        $this->assertStringContainsString('<'.$first->message_id_header.'>', $references);
        $this->assertStringEndsWith('<'.$reply->imap_message_id.'>', $references);
        $this->assertStringContainsString('Would Tuesday or Wednesday', $email->getTextBody());
        $this->assertStringContainsString('Umid Testov', $email->getTextBody(), 'the template signs the letter');

        $letter = $this->answerOf($reply);
        $this->assertSame(Message::SENT, $letter->status);
        $this->assertSame($this->approver->id, $letter->approved_by_user_id);
        $this->assertNotNull($reply->fresh()->handled_at, 'answered = handled');
        $this->assertTrue(SendLogEntry::query()->where('message_id', $letter->id)->where('outcome', 'sent')->exists());
        foreach (['message.approved' => 'user', 'message.sent' => 'system', 'reply.handled' => 'system'] as $action => $actor) {
            $id = $action === 'reply.handled' ? $reply->id : $letter->id;
            $this->assertTrue(AuditEntry::query()->where('action', $action)->where('entity_id', $id)->where('actor', $actor)->exists(), $action);
        }

        // A reply letter never uses the cold sequence's warm-up room, and the lead stays where it was.
        $this->assertSame(1, $pool->usedOn($this->sender, $pool->day($this->now)));
        $this->assertSame(Stage::REPLIED, $this->companyOf($reply)->stage);
        $this->assertSame([], app(SendDispatcher::class)->run($this->now->copy()->addMinute()), 'nothing left to send');
    }

    public function test_the_persons_edits_are_what_goes_out_and_are_audited(): void
    {
        $reply = $this->draftedAnswer();
        $edited = "Dear Jane,\n\nThank you. Could we speak on Thursday at 11:00 your time?\n\nKind regards,";

        $this->approve($reply, 'Re: RE: '.self::FIRST_SUBJECT, $edited)->assertOk()->assertJsonPath('outcome.status', 'sent');

        $email = $this->outbox()[0];
        $this->assertStringContainsString('Thursday at 11:00', $email->getTextBody());
        $this->assertStringNotContainsString('Tuesday or Wednesday', $email->getTextBody());
        $this->assertSame('Re: '.self::FIRST_SUBJECT, $email->getSubject());
        $letter = $this->answerOf($reply);
        $this->assertSame($edited, $letter->body);
        $edit = AuditEntry::query()->where('action', 'message.edited')->where('entity_id', $letter->id)->where('actor', 'user')->firstOrFail();
        $this->assertSame(Message::hashOf($letter->subject, $edited), $edit->payload_json['body_hash']);
        $this->assertSame(self::ANSWER, $edit->payload_json['previous_body']);
    }

    public function test_the_person_may_add_a_new_link_such_as_a_meeting(): void
    {
        // Owner 2026-10-15: a person sets up a Google Meet and sends its link; the
        // "no new links" rule guards Claude's drafts, not the person's own text.
        $reply = $this->draftedAnswer();
        $edited = "Dear Jane,\n\nThank you. Let us meet on Friday, 23 October at 14:00 Tashkent time.\nGoogle Meet: https://meet.google.com/qui-iewu-wzw\n\nKind regards,";

        $this->approve($reply, null, $edited)->assertOk()->assertJsonPath('outcome.status', 'sent');

        $this->assertStringContainsString('https://meet.google.com/qui-iewu-wzw', $this->outbox()[0]->getTextBody());
    }

    public function test_a_draft_claude_replaced_after_the_person_opened_it_is_not_approved(): void
    {
        $reply = $this->draftedAnswer();
        $seen = $this->answerOf($reply)->body_hash;
        $this->answerOf($reply)->update(['body' => self::ANSWER."\n"]);

        $this->approve($reply, hash: $seen)->assertStatus(422)->assertJsonPath('reason', 'not_approvable');
        $this->assertSame(Message::DRAFT, $this->answerOf($reply)->status);
        $this->assertCount(0, $this->outbox());
    }

    public function test_only_an_approver_approves_and_a_signature_is_refused(): void
    {
        $reply = $this->draftedAnswer();

        $this->approve($reply, as: $this->tuman())->assertForbidden();
        $this->approve($reply, body: self::ANSWER."\nUmid Testov")->assertStatus(422)->assertJsonPath('reason', 'invalid_input');

        $this->assertSame(Message::DRAFT, $this->answerOf($reply)->status);
        $this->assertCount(0, $this->outbox());
    }

    public function test_hard_rules_still_block_at_approval(): void
    {
        config(['outreach.blocked_countries' => ['XB']]);
        $this->country('XB')->forceFill(['timezone' => 'Europe/Berlin'])->save();

        $hit = $this->draftedAnswer(['sanctions_status' => 'hit']);
        $blocked = $this->draftedAnswer(['country_code' => 'XB']);
        $gone = $this->draftedAnswer();
        $this->contactOf($gone)->forceFill(['unsubscribed_at' => now()])->save();
        $suppressed = $this->draftedAnswer();
        Suppression::query()->create(['email' => strtolower($this->contactOf($suppressed)->email), 'reason' => 'unsubscribed']);

        foreach (['hit' => $hit, 'blocked' => $blocked, 'unsubscribed' => $gone, 'suppressed' => $suppressed] as $case => $reply) {
            $this->approve($reply)->assertStatus(422)->assertJsonPath('reason', 'not_approvable');
            $this->assertSame(Message::DRAFT, $this->answerOf($reply)->status, $case);
        }
        $this->assertCount(0, $this->outbox());
    }

    public function test_hard_rules_still_block_at_send_time_but_the_series_stop_does_not(): void
    {
        config(['outreach.blocked_countries' => ['XB']]);
        $guard = app(SendGuard::class);
        $approved = function (Reply $reply): Message {
            $letter = $this->answerOf($reply);
            $letter->forceFill(['status' => Message::APPROVED, 'approved_by_user_id' => $this->approver->id, 'approved_at' => now()])->save();

            return $letter->fresh(['contact.company.country']);
        };

        // The lead replied, so a cold letter would be cancelled (conversation_started); the answer goes.
        $this->assertSame(GuardDecision::SEND, $guard->check($approved($this->draftedAnswer()))->action);

        $hit = $approved($this->draftedAnswer());
        $hit->contact->company->forceFill(['sanctions_status' => 'hit'])->save();
        $this->assertSame('sanctions_hit', $guard->check($hit->fresh(['contact.company.country']))->reason);

        $blocked = $approved($this->draftedAnswer());
        $this->country('XB');
        $blocked->contact->company->forceFill(['country_code' => 'XB'])->save();
        $this->assertSame('country_blocked', $guard->check($blocked->fresh(['contact.company.country']))->reason);

        $suppressed = $approved($this->draftedAnswer());
        Suppression::query()->create(['email' => strtolower($suppressed->contact->email), 'reason' => 'unsubscribed']);
        $this->assertSame('suppressed', $guard->check($suppressed->fresh(['contact.company.country']))->reason);

        $declined = $approved($this->draftedAnswer());
        Reply::query()->whereKey($declined->reply_id)->update(['classification' => 'declined']);
        $this->assertSame(GuardDecision::CANCEL, $guard->check($declined->fresh(['contact.company.country']))->action);
    }

    public function test_paused_sending_keeps_it_approved_and_the_dispatcher_sends_it_later(): void
    {
        $control = app(SendControl::class);
        $control->stop(Actor::ui($this->approver), SendControl::PAUSE, 'test');
        $reply = $this->draftedAnswer();

        $this->approve($reply)->assertOk()
            ->assertJsonPath('outcome.status', 'queued')
            ->assertJsonPath('outcome.reason', 'pause')
            ->assertJsonPath('reply.answer.state', 'queued');
        $this->assertSame(Message::APPROVED, $this->answerOf($reply)->status);
        $this->assertCount(0, $this->outbox());
        $this->assertNull($reply->fresh()->handled_at);

        $control->clear(Actor::ui($this->approver), SendControl::PAUSE);
        $counts = app(SendDispatcher::class)->run($this->now->copy()->addMinute());

        $this->assertSame(['sent' => 1], $counts, 'outside business hours and over every cold cap, still sent');
        $this->assertSame(Message::SENT, $this->answerOf($reply)->status);
        $this->assertNotNull($reply->fresh()->handled_at);
    }

    public function test_sending_off_keeps_it_approved_until_sending_is_on(): void
    {
        config(['outreach.send.mode' => 'off']);
        $reply = $this->draftedAnswer();

        $this->approve($reply)->assertOk()->assertJsonPath('outcome.status', 'queued')->assertJsonPath('outcome.reason', 'mode_off');
        $this->assertSame(Message::APPROVED, $this->answerOf($reply)->status);
        $this->assertSame([], app(SendDispatcher::class)->run($this->now));

        config(['outreach.send.mode' => 'live']);
        $this->assertSame(['sent' => 1], app(SendDispatcher::class)->run($this->now->copy()->addMinute()));
        $this->assertCount(1, $this->outbox());
    }

    public function test_cancel_drops_the_answer_and_the_reply_needs_one_again(): void
    {
        $reply = $this->draftedAnswer();
        $letter = $this->answerOf($reply);

        $this->actingAs($this->approver, 'sanctum')->postJson(self::BASE.'/replies/'.$reply->id.'/answer/cancel')
            ->assertOk()->assertJsonPath('reply.answer.state', 'needed');

        $this->assertSame(Message::CANCELLED, $letter->fresh()->status);
        $this->assertTrue(AuditEntry::query()->where('action', 'message.cancelled')->where('entity_id', $letter->id)->where('actor', 'user')->exists());
        $ids = collect($this->actingAs($this->approver, 'sanctum')->getJson(self::BASE.'/replies?answer=needed&per_page=100')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($reply->id, $ids);
    }

    public function test_reply_letters_stay_out_of_the_cold_approval_queue(): void
    {
        $reply = $this->draftedAnswer();
        $letter = $this->answerOf($reply);

        foreach (['today', 'upcoming', 'blocked'] as $view) {
            $ids = collect($this->actingAs($this->approver, 'sanctum')->getJson(self::BASE.'/approvals?per_page=200&view='.$view)->assertOk()->json('data'))->pluck('id');
            $this->assertNotContains($letter->id, $ids, $view);
        }

        try {
            app(ApprovalService::class)->approve(Actor::ui($this->approver), $letter->id, $letter->body_hash);
            $this->fail('a reply letter is approved only in «Жавоблар»');
        } catch (RuleViolation $e) {
            $this->assertSame('reply_letter', $e->context['check'] ?? null);
        }
    }

    public function test_an_answer_to_our_reply_letter_threads_back_to_it_and_spares_other_answers(): void
    {
        $reply = $this->draftedAnswer();
        $this->approve($reply)->assertOk()->assertJsonPath('outcome.status', 'sent');
        $ours = $this->answerOf($reply);
        // A second, still unanswered reply of the same contact has its own draft answer.
        $other = Reply::query()->create([
            'message_id' => $reply->message_id, 'company_id' => $reply->company_id, 'contact_id' => $reply->contact_id,
            'kind' => 'reply', 'from_email' => $reply->from_email, 'received_at' => now(), 'subject' => 'Re: x',
            'body_text' => 'One more question.', 'imap_message_id' => 'in-'.Str::uuid().'@mail.example', 'classification' => 'later',
        ]);
        $pending = Message::query()->create([
            'contact_id' => $reply->contact_id, 'reply_id' => $other->id, 'letter_kind' => 'reply', 'sequence_step' => 0,
            'language' => 'en', 'subject' => 'Re: x', 'body' => self::ANSWER, 'status' => Message::DRAFT,
        ]);

        $answer = app(InboundProcessor::class)->process(new InboundMail(
            'in-'.Str::uuid().'@mail.example',
            [$ours->message_id_header, $this->firstLetterOf($reply)->message_id_header],
            $reply->from_email, 'Re: Re: '.self::FIRST_SUBJECT, 'Thursday works.', now(), 'reply',
        ));

        $this->assertSame($ours->id, $answer->message_id, 'anchored to our reply letter');
        $this->assertSame(Message::REPLIED, $ours->fresh()->status);
        $this->assertSame(Message::DRAFT, $pending->fresh()->status, 'a reply never cancels a pending answer');
        $this->assertSame(Stage::REPLIED, $this->companyOf($reply)->stage);
    }

    // ── A letter written by hand in «Жавоблар» (owner request 2026-10-17) ────────────────────────────────────

    private function write(Reply $reply, array $payload, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->approver, 'sanctum')->postJson(self::BASE.'/replies/'.$reply->id.'/answer/write', $payload);
    }

    public function test_a_person_writes_the_answer_by_hand_saves_it_then_replaces_it(): void
    {
        $reply = $this->repliedLead($this->tuman());
        $this->actingAs($this->approver, 'sanctum')->getJson(self::BASE.'/replies/'.$reply->id)->assertOk()
            ->assertJsonPath('reply.answer.state', 'needed')
            ->assertJsonPath('reply.answer.suggested_subject', 'Re: '.self::FIRST_SUBJECT);

        $this->write($reply, ['body' => "Dear Jane,\n\nThank you. Here is our meeting link: https://meet.example/abc\n\nKind regards,"])
            ->assertOk()->assertJsonPath('reply.answer.state', 'draft')->assertJsonPath('outcome', null);
        $letter = $this->answerOf($reply);
        $this->assertSame('person', $letter->drafted_by);
        $this->assertSame('Re: '.self::FIRST_SUBJECT, $letter->subject, 'threaded subject when none is given');
        $this->assertTrue(AuditEntry::query()->where('action', 'reply_letter.drafted')->where('entity_id', $letter->id)->where('actor', 'user')->exists());

        $this->write($reply, ['subject' => 'RE: re: '.self::FIRST_SUBJECT, 'body' => self::ANSWER])->assertOk();
        $this->assertSame(1, Message::query()->where('reply_id', $reply->id)->count(), 'replaced in place');
        $this->assertSame(self::ANSWER, $this->answerOf($reply)->body);
        $this->assertSame('Re: '.self::FIRST_SUBJECT, $this->answerOf($reply)->subject);
        $this->assertCount(0, $this->outbox());
    }

    public function test_a_hand_written_answer_is_saved_and_sent_in_one_step(): void
    {
        $reply = $this->repliedLead($this->tuman());

        $this->write($reply, ['body' => self::ANSWER, 'send' => true])->assertOk()
            ->assertJsonPath('outcome.status', 'sent')->assertJsonPath('reply.answer.state', 'sent');

        $this->assertCount(1, $this->outbox());
        $letter = $this->answerOf($reply);
        $this->assertSame(Message::SENT, $letter->status);
        $this->assertSame($this->approver->id, $letter->approved_by_user_id);
        // A second click finds the answer sent: nothing goes twice.
        $this->write($reply, ['body' => self::ANSWER, 'send' => true])->assertStatus(422)->assertJsonPath('reason', 'not_draftable');
        $this->assertCount(1, $this->outbox());
    }

    public function test_writing_by_hand_needs_an_approver_and_the_rules_still_apply(): void
    {
        $owner = $this->tuman();
        $own = $this->repliedLead($owner);
        $foreign = $this->repliedLead($this->viloyat());

        $this->write($own, ['body' => self::ANSWER], $owner)->assertForbidden();             // no outreach.approve
        $this->write($foreign, ['body' => self::ANSWER], $owner)->assertForbidden();         // read-only observer
        $this->write($own, ['body' => self::ANSWER."\nUmid Testov"])->assertStatus(422)->assertJsonPath('reason', 'invalid_input');
        $this->write($own, ['body' => "Dear {name},\n\nThanks for your note, we would like to talk.\n\nKind regards,"])->assertStatus(422);
        $declined = $this->repliedLead($owner, reply: ['classification' => 'declined']);
        $this->write($declined, ['body' => self::ANSWER])->assertStatus(422)->assertJsonPath('reason', 'not_draftable');

        $this->assertSame(0, Message::query()->whereIn('reply_id', [$own->id, $foreign->id, $declined->id])->count());
    }
}
