<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Models\Suppression;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\Inbox\InboundMail;
use App\Domains\Advisor\Outreach\Services\Inbox\InboundProcessor;
use App\Domains\Advisor\Outreach\Services\Sending\Dns;
use App\Domains\Advisor\Outreach\Services\Sending\LetterSender;
use App\Domains\Advisor\Outreach\Services\Sending\ProviderHolds;
use App\Domains\Advisor\Outreach\Services\Sending\RecipientProvider;
use App\Domains\Advisor\Outreach\Services\Sending\SendControl;
use App\Domains\Advisor\Outreach\Services\Sending\SenderPool;
use App\Domains\Advisor\Outreach\Services\Sending\SendingAdmin;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\Advisor\Outreach\Support\TakenBack;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Incoming mail without AI: parsing (reply / auto-reply / unsubscribe /
 * bounce) from raw RFC 822 text, and the consequences on letters, contacts,
 * leads and the suppression list.
 */
class InboundMailTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // No network in tests: "ms-*" domains are hosted by Microsoft 365, "pp-*" filtered by Proofpoint,
        // "ppe-*" by Proofpoint Essentials; others have no MX (provider = the domain).
        $this->app->instance(Dns::class, new class extends Dns
        {
            public function mx(string $domain): array
            {
                return match (true) {
                    str_starts_with($domain, 'ms-') => [$domain.'.mail.protection.outlook.com'],
                    str_starts_with($domain, 'pp-') => ['mx0a-00123401.pphosted.com', 'mx0b-00123401.pphosted.com'],
                    str_starts_with($domain, 'ppe-') => ['mx1-us1.ppe-hosted.com', 'mx2-us1.ppe-hosted.com'],
                    default => [],
                };
            }
        });
    }

    /** A sent first letter with an approved follow-up waiting. @return array{0: Message, 1: Message} */
    private function sentSeries(?string $domain = null): array
    {
        $company = $this->company($this->tuman(), ['tier' => 'A', 'sanctions_status' => 'clear', 'stage' => Stage::SENT]
            + ($domain !== null ? ['domain' => $domain] : []));
        $contact = $this->contact($company, ['email' => 'ceo@'.$company->domain]);
        $series = (string) Str::uuid();

        $first = $this->draft($contact, ['series_id' => $series]);
        $first->forceFill(['status' => Message::SENT, 'sent_at' => now(), 'message_id_header' => Str::uuid().'@invest.test'])->save();
        $second = $this->draft($contact, ['series_id' => $series, 'sequence_step' => 2]);
        $second->forceFill(['status' => Message::APPROVED, 'approved_by_user_id' => $this->viloyat()->id, 'approved_at' => now()])->save();

        return [$first->fresh(), $second->fresh()];
    }

    private function raw(string $from, string $subject, string $body, array $headers = []): string
    {
        $lines = array_merge([
            'From: Jane <'.$from.'>',
            'To: team@invest.test',
            'Subject: '.$subject,
            'Date: Wed, 07 Oct 2026 10:00:00 +0200',
            'Message-ID: <'.Str::uuid().'@client.test>',
            'Content-Type: text/plain; charset=utf-8',
        ], $headers);

        return implode("\r\n", $lines)."\r\n\r\n".$body."\r\n";
    }

    /** Gmail's real wording when it refuses our IP. */
    private const IP_BLOCK = "550-5.7.1 [89.249.62.68] The IP you're using to send mail is not authorized to send email directly to our servers.";

    private function dsn(string $failed, string $status, string $originalId, ?string $diagnostic = null): string
    {
        $b = 'b'.Str::random(8);

        return implode("\r\n", [
            'From: Mail Delivery System <MAILER-DAEMON@mx.client.test>',
            'To: bounce@invest.test',
            'Subject: Undelivered Mail Returned to Sender',
            'Message-ID: <'.Str::uuid().'@mx.client.test>',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="'.$b.'"',
            '', '--'.$b, 'Content-Type: text/plain', '', 'Delivery failed.',
            '--'.$b, 'Content-Type: message/delivery-status', '',
            'Reporting-MTA: dns; mx.client.test', '', 'Final-Recipient: rfc822; '.$failed, 'Action: failed', 'Status: '.$status,
            ...($diagnostic !== null ? ['Diagnostic-Code: smtp; '.$diagnostic] : []),
            '--'.$b, 'Content-Type: text/rfc822-headers', '', 'Message-ID: <'.$originalId.'>', 'Subject: Delivery center in Khorezm',
            '--'.$b.'--', '',
        ]);
    }

    private function process(string $raw): ?Reply
    {
        return app(InboundProcessor::class)->process(InboundMail::parse($raw));
    }

    public function test_parser_sorts_mail_kinds(): void
    {
        $this->assertSame('reply', InboundMail::parse($this->raw('a@x.test', 'Re: Khorezm', "Sounds interesting, let's talk.\n\n> If you would rather not hear from us again: https://x/unsubscribe"))->kind);
        $this->assertSame('auto_reply', InboundMail::parse($this->raw('a@x.test', 'Automatic reply: Khorezm', 'I am out of office'))->kind);
        $this->assertSame('auto_reply', InboundMail::parse($this->raw('a@x.test', 'Re: Khorezm', 'Away', ['Auto-Submitted: auto-replied']))->kind);
        $this->assertSame('unsubscribe', InboundMail::parse($this->raw('a@x.test', 'Re: Khorezm', 'Please remove me from your list.'))->kind);
        $this->assertSame('unsubscribe', InboundMail::parse($this->raw('a@x.test', 'Re: Khorezm', 'Пожалуйста, не пишите нам больше.'))->kind);

        $bounce = InboundMail::parse($this->dsn('gone@x.test', '5.1.1', 'orig@invest.test'));
        $this->assertSame('bounce', $bounce->kind);
        $this->assertTrue($bounce->isHardBounce());
        $this->assertSame('gone@x.test', $bounce->bounceRecipient);
        $this->assertContains('orig@invest.test', $bounce->references);
    }

    public function test_reply_marks_letter_stops_series_and_moves_lead(): void
    {
        [$first, $second] = $this->sentSeries();

        $reply = $this->process($this->raw($first->contact->email, 'Re: '.$first->subject, 'Yes, send details.', ['In-Reply-To: <'.$first->message_id_header.'>']));

        $this->assertSame($first->id, $reply->message_id);
        $this->assertSame($first->contact->company_id, $reply->company_id);
        $this->assertNull($reply->classification, 'meaning is classified later by Claude or a person');
        $this->assertSame(Message::REPLIED, $first->fresh()->status);
        $this->assertSame(Message::CANCELLED, $second->fresh()->status);
        $this->assertSame(Stage::REPLIED, $first->contact->company->fresh()->stage);
        $this->assertTrue(AuditEntry::query()->where('action', 'inbound.received')->where('entity_id', $reply->id)->exists());
    }

    public function test_reply_from_known_address_without_thread_headers_is_linked_only(): void
    {
        [$first] = $this->sentSeries();

        $reply = $this->process($this->raw(strtoupper($first->contact->email), 'Your letter', 'We are interested.'));

        $this->assertSame($first->contact_id, $reply->contact_id);
        $this->assertNull($reply->message_id);
        // Linked for people/Claude, but an unanchored From can be forged: no state change.
        $this->assertSame(Stage::SENT, $first->contact->company->fresh()->stage);
    }

    public function test_auto_reply_does_not_stop_the_series(): void
    {
        [$first, $second] = $this->sentSeries();

        $this->process($this->raw($first->contact->email, 'Out of office', 'Back on Monday', ['In-Reply-To: <'.$first->message_id_header.'>']));

        $this->assertSame(Message::SENT, $first->fresh()->status);
        $this->assertSame(Message::APPROVED, $second->fresh()->status);
    }

    public function test_unsubscribe_request_is_honoured_immediately(): void
    {
        [$first, $second] = $this->sentSeries();

        $this->process($this->raw($first->contact->email, 'Re: Khorezm', 'Unsubscribe', ['In-Reply-To: <'.$first->message_id_header.'>']));

        $this->assertNotNull($first->contact->fresh()->unsubscribed_at);
        $this->assertSame(Message::CANCELLED, $second->fresh()->status);
        $this->assertTrue(Suppression::query()->where('email', $first->contact->email)->where('reason', 'unsubscribed')->exists());
        $this->assertSame(Stage::CLOSED_UNSUBSCRIBED, $first->contact->company->fresh()->stage);
    }

    public function test_hard_bounce_invalidates_email_and_soft_bounce_does_not(): void
    {
        [$first, $second] = $this->sentSeries();

        $this->process($this->dsn($first->contact->email, '4.2.2', $first->message_id_header));
        $this->assertSame('verified', $first->contact->fresh()->email_status);
        $this->assertSame(Message::SENT, $first->fresh()->status);

        $this->process($this->dsn($first->contact->email, '5.1.1', $first->message_id_header));
        $this->assertSame(Message::BOUNCED, $first->fresh()->status);
        $this->assertSame('invalid', $first->contact->fresh()->email_status);
        $this->assertSame(Message::CANCELLED, $second->fresh()->status);
        $this->assertTrue(Suppression::query()->where('email', $first->contact->email)->where('reason', 'hard_bounce')->exists());
    }

    public function test_forged_dsn_not_tied_to_our_letter_changes_nothing(): void
    {
        // Security review HIGH: anyone can mail the inbox a DSN naming a real lead.
        [$first, $second] = $this->sentSeries();

        $reply = $this->process($this->dsn($first->contact->email, '5.1.1', 'not-ours@attacker.test'));

        $this->assertSame('bounce', $reply->kind);
        $this->assertSame('verified', $first->contact->fresh()->email_status);
        $this->assertSame(Message::SENT, $first->fresh()->status);
        $this->assertSame(Message::APPROVED, $second->fresh()->status);
        $this->assertFalse(Suppression::query()->where('email', $first->contact->email)->exists());
    }

    public function test_dsn_for_our_letter_but_another_recipient_changes_nothing(): void
    {
        [$first] = $this->sentSeries();
        [$victim] = $this->sentSeries();

        $this->process($this->dsn($victim->contact->email, '5.1.1', $first->message_id_header));

        $this->assertSame('verified', $victim->contact->fresh()->email_status);
        $this->assertFalse(Suppression::query()->where('email', $victim->contact->email)->exists());
    }

    public function test_spoofed_from_without_thread_reference_is_stored_but_not_acted_on(): void
    {
        [$first, $second] = $this->sentSeries();

        $unsub = $this->process($this->raw($first->contact->email, 'Stop', 'Please unsubscribe me.'));
        $reply = $this->process($this->raw($first->contact->email, 'Hello', 'Interested.'));

        $this->assertSame($first->contact_id, $unsub->contact_id, 'linked for people to see');
        $this->assertNull($first->contact->fresh()->unsubscribed_at);
        $this->assertSame(Message::APPROVED, $second->fresh()->status);
        $this->assertSame(Stage::SENT, $first->contact->company->fresh()->stage);
        $this->assertNull($unsub->classification, 'unanchored opt-out needs a person/Claude decision');
        $this->assertSame('reply', $reply->kind);
    }

    public function test_same_mail_imported_twice_is_stored_once(): void
    {
        [$first] = $this->sentSeries();
        $raw = $this->raw($first->contact->email, 'Re: x', 'Hello', ['In-Reply-To: <'.$first->message_id_header.'>']);

        $this->assertNotNull($this->process($raw));
        $this->assertNull($this->process($raw));
        $this->assertSame(1, Reply::query()->where('contact_id', $first->contact_id)->count());
    }

    public function test_policy_block_requeues_the_letter_and_keeps_the_contact(): void
    {
        // Gmail's "550 5.7.1 The IP you're using ... is not authorized" rejects OUR server, not the address.
        [$first, $second] = $this->sentSeries();

        $this->process($this->dsn($first->contact->email, '5.7.1', $first->message_id_header, self::IP_BLOCK));

        $letter = $first->fresh();
        $this->assertSame(Message::APPROVED, $letter->status, 'back in the queue');
        $this->assertTrue($letter->scheduled_for->greaterThan(now()->addHours(12)), 'retried the next day');
        $this->assertStringStartsWith('policy_block:5.7.1', (string) $letter->last_error);
        $this->assertSame('verified', $first->contact->fresh()->email_status);
        $this->assertFalse(Suppression::query()->where('email', $first->contact->email)->exists());
        $this->assertSame(Message::APPROVED, $second->fresh()->status, 'the series goes on');
    }

    public function test_other_permanent_failures_bounce_the_letter_but_keep_the_address(): void
    {
        [$first, $second] = $this->sentSeries();

        $this->process($this->dsn($first->contact->email, '5.2.2', $first->message_id_header));   // mailbox full

        $this->assertSame(Message::BOUNCED, $first->fresh()->status);
        $this->assertSame(Message::CANCELLED, $second->fresh()->status);
        $this->assertSame('verified', $first->contact->fresh()->email_status);
        $this->assertFalse(Suppression::query()->where('email', $first->contact->email)->exists());
    }

    public function test_a_policy_block_sets_only_that_provider_aside_and_sending_goes_on(): void
    {
        // Microsoft refuses us: its customers wait 24 h, everyone else is still mailed.
        [$a] = $this->sentSeries('ms-'.Str::lower(Str::random(6)).'.test');
        [$b] = $this->sentSeries('ms-'.Str::lower(Str::random(6)).'.test');

        $this->process($this->dsn($a->contact->email, '5.7.1', $a->message_id_header, self::IP_BLOCK));
        $this->process($this->dsn($b->contact->email, '5.7.1', $b->message_id_header, self::IP_BLOCK));

        $this->assertNull(app(SendControl::class)->stopReason(), 'one provider blocking us never stops everything');
        $this->assertArrayHasKey('outlook.com', app(ProviderHolds::class)->active(now()));
        $providers = app(RecipientProvider::class);
        $this->assertTrue($providers->isHeld('ceo@ms-other.test'), 'other Microsoft-hosted leads wait');
        $this->assertFalse($providers->isHeld('ceo@selfhosted.test'));
    }

    public function test_our_own_server_refusing_tls_less_hosts_requeues_without_blaming_anyone(): void
    {
        // 2026-09-28: our Mailcow enforced outbound TLS and bounced two .by hosts itself (5.7.4).
        [$first, $second] = $this->sentSeries();

        $this->process($this->dsn($first->contact->email, '5.7.4', $first->message_id_header, 'TLS is required, but was not offered by host mail.st.by[178.124.146.43]'));

        $letter = $first->fresh();
        $this->assertSame(Message::APPROVED, $letter->status, 'retried, nothing wrong with the recipient');
        $this->assertStringStartsWith('own_server:5.7.4', (string) $letter->last_error);
        $this->assertSame([], app(ProviderHolds::class)->active(now()), 'no provider is held');
        $this->assertSame('verified', $first->contact->fresh()->email_status);
        $this->assertSame(Message::APPROVED, $second->fresh()->status);
    }

    public function test_a_recipients_own_policy_rejection_is_set_aside_not_a_provider_block(): void
    {
        // 2026-09-28: one Microsoft 365 tenant rejected SPF (5.7.23); that is not Microsoft blocking us.
        [$first] = $this->sentSeries('ms-'.Str::lower(Str::random(6)).'.test');

        $this->process($this->dsn($first->contact->email, '5.7.23', $first->message_id_header,
            '550 5.7.23 The message was rejected because of Sender Policy Framework violation'));

        $this->assertSame(Message::BOUNCED, $first->fresh()->status, 'set aside');
        $this->assertSame([], app(ProviderHolds::class)->active(now()), 'outlook.com stays open');
        $this->assertSame('verified', $first->contact->fresh()->email_status);
        $this->assertFalse(app(RecipientProvider::class)->isHeld('ceo@ms-other.test'));
    }

    public function test_the_28_september_trio_does_not_stop_sending(): void
    {
        foreach (['5.7.4' => 'TLS is required, but was not offered by host mail.st.by', '5.7.23' => '550 5.7.23 SPF violation'] as $status => $diag) {
            foreach (range(1, 2) as $_) {
                [$letter] = $this->sentSeries();
                $this->process($this->dsn($letter->contact->email, $status, $letter->message_id_header, $diag));
            }
        }

        $this->assertNull(app(SendControl::class)->stopReason());
    }

    public function test_blocks_from_three_different_providers_stop_sending_for_a_person_to_check(): void
    {
        // Three unrelated receivers refusing us means our own IP is the problem.
        foreach (range(1, 3) as $i) {
            $this->assertNull(app(SendControl::class)->stopReason(), "still sending before block {$i}");
            [$letter] = $this->sentSeries();
            $this->process($this->dsn($letter->contact->email, '5.7.1', $letter->message_id_header, self::IP_BLOCK));
        }

        $this->assertSame(SendControl::BREAKER, app(SendControl::class)->stopReason());
    }

    public function test_proofpoint_and_proofpoint_essentials_count_as_one_provider_toward_the_breaker(): void
    {
        // 2026-10-10: pphosted.com and ppe-hosted.com share one reputation system, yet counted as two providers.
        foreach (['pp-', 'ppe-', ''] as $prefix) {
            [$letter] = $this->sentSeries($prefix.Str::lower(Str::random(8)).'.test');
            $this->process($this->dsn($letter->contact->email, '5.7.1', $letter->message_id_header, self::IP_BLOCK));
        }

        $this->assertNull(app(SendControl::class)->stopReason(), 'Proofpoint + one other receiver are two providers, not three');
        $holds = app(ProviderHolds::class)->active(now());
        $this->assertArrayHasKey('pphosted.com', $holds, 'each hold keeps the provider that refused');
        $this->assertArrayHasKey('ppe-hosted.com', $holds);

        [$third] = $this->sentSeries();
        $this->process($this->dsn($third->contact->email, '5.7.1', $third->message_id_header, self::IP_BLOCK));
        $this->assertSame(SendControl::BREAKER, app(SendControl::class)->stopReason(), 'a third provider family stops sending');
    }

    /** An anchored "not authorized" IP-block bounce for a fresh letter to `$domain` (random, without MX, if null). */
    private function policyBlock(?string $domain = null): void
    {
        [$letter] = $this->sentSeries($domain);
        $this->process($this->dsn($letter->contact->email, '5.7.1', $letter->message_id_header, self::IP_BLOCK));
    }

    private function microsoftDomain(): string
    {
        return 'ms-'.Str::lower(Str::random(8)).'.test';
    }

    public function test_holds_from_before_a_person_reset_the_breaker_do_not_trip_it_again(): void
    {
        // 2026-10-10: after the manual reset the three old holds were still active, so one new refusal re-tripped it.
        foreach (range(1, 3) as $_) {
            $this->policyBlock();
        }
        $this->assertSame(SendControl::BREAKER, app(SendControl::class)->stopReason());

        $this->travel(30)->minutes();
        app(SendingAdmin::class)->resetBreaker(Actor::ui($this->viloyat()));
        $this->travel(30)->minutes();

        $this->policyBlock();
        $this->assertNull(app(SendControl::class)->stopReason(), 'one new refusal after the reset');
        $this->assertCount(4, app(ProviderHolds::class)->active(now()), 'the old holds still keep their customers waiting');

        $this->policyBlock();
        $this->policyBlock();
        $this->assertSame(SendControl::BREAKER, app(SendControl::class)->stopReason(), 'three new refusals after the reset');
    }

    public function test_a_provider_held_before_the_reset_refusing_again_is_not_a_new_refusal(): void
    {
        // A late DSN of a block the person already saw only extends that hold.
        $this->policyBlock($this->microsoftDomain());
        $this->policyBlock();
        $this->policyBlock();
        $this->travel(30)->minutes();
        app(SendingAdmin::class)->resetBreaker(Actor::ui($this->viloyat()));
        $this->travel(30)->minutes();

        $this->policyBlock($this->microsoftDomain());   // outlook.com again
        $this->policyBlock();

        $this->assertNull(app(SendControl::class)->stopReason(), 'only one provider is new since the reset');
    }

    public function test_a_reset_made_before_resets_were_stored_still_counts(): void
    {
        // Resets before 2026-10-10 left only the audit entry "send.breaker_off".
        foreach (range(1, 3) as $_) {
            $this->policyBlock();
        }
        $this->travel(30)->minutes();
        DB::connection('advisor')->table('outreach_send_state')->where('key', SendControl::BREAKER)->update(['value' => null]);
        app(AuditLogger::class)->log(Actor::ui($this->viloyat()), 'send.breaker_off', 'send_state', SendControl::BREAKER);
        $this->travel(30)->minutes();

        $this->policyBlock();

        $this->assertNull(app(SendControl::class)->stopReason());
    }

    public function test_the_automatic_reset_of_the_smtp_breaker_does_not_forgive_refusals(): void
    {
        // Nobody looked at the provider holds when the SMTP breaker reopened itself after its cool-down.
        $this->policyBlock();
        $this->policyBlock();
        $control = app(SendControl::class);
        $control->stop(Actor::system(), SendControl::BREAKER, LetterSender::SMTP_BREAKER_REASON);
        $this->travel(31)->minutes();
        $control->clear(Actor::system(), SendControl::BREAKER);
        $this->travel(1)->minutes();

        $this->policyBlock();

        $this->assertSame(SendControl::BREAKER, $control->stopReason(), 'three providers refused us since the last reset by a person');
    }

    /** A mailbox on day 3 of the production ramp (500/day), and a sent letter of it to `$domain`. @return array{0: Sender, 1: Message} */
    private function warmingLetter(string $domain): array
    {
        config(['outreach.send.warmup' => [100, 400, 400, 500, 600, 750, 900, 1000], 'outreach.send.warmup_step_days' => 1]);
        $sender = Sender::query()->create([
            'email' => 'warm'.Str::lower(Str::random(6)).'@invest.test', 'mailer' => 'outreach', 'display_name' => 'Team',
            'warmup_started_on' => app(SenderPool::class)->day(now())->subDays(3)->toDateString(), 'daily_cap_max' => 1000,
        ]);
        [$letter] = $this->sentSeries($domain);
        $letter->forceFill(['sender_id' => $sender->id])->save();

        return [$sender, $letter];
    }

    public function test_a_new_provider_block_holds_the_warmup_of_the_mailbox_that_sent_the_letter(): void
    {
        [$sender, $letter] = $this->warmingLetter('pp-'.Str::lower(Str::random(8)).'.test');
        $startedOn = $sender->warmup_started_on->toDateString();

        $this->process($this->dsn($letter->contact->email, '5.7.1', $letter->message_id_header, self::IP_BLOCK));

        $sender = $sender->fresh();
        $this->assertSame(Carbon::parse($startedOn)->addDays(2)->toDateString(), $sender->warmup_started_on->toDateString());
        $this->assertSame(500, $sender->capOn(app(SenderPool::class)->day(now())->addDay()), 'tomorrow stays at today\'s 500');
        $audit = AuditEntry::query()->where('action', 'sender.warmup_held')->where('entity_id', $sender->id)->sole();
        $this->assertSame('pphosted.com', $audit->payload_json['provider']);
        $this->assertSame('policy_block:5.7.1', $audit->payload_json['reason']);
    }

    public function test_a_block_from_an_already_held_provider_family_leaves_the_warmup_alone(): void
    {
        app(ProviderHolds::class)->hold('pphosted.com', 'policy_block:5.0.0', now());
        [$sender, $letter] = $this->warmingLetter('ppe-'.Str::lower(Str::random(8)).'.test');
        $startedOn = $sender->warmup_started_on->toDateString();

        $this->process($this->dsn($letter->contact->email, '5.7.1', $letter->message_id_header, self::IP_BLOCK));

        $this->assertSame($startedOn, $sender->fresh()->warmup_started_on->toDateString(), 'Proofpoint was already refusing us: not a new block');
        $this->assertFalse(AuditEntry::query()->where('action', 'sender.warmup_held')->where('entity_id', $sender->id)->exists());
    }

    /**
     * What Mailcow's Postfix returns (with smtp_skip_5xx_greeting = no) when a
     * Proofpoint MX refuses us in its SMTP greeting: no enhanced status code in
     * the reply, so Status 5.0.0; the human part is folded by Postfix.
     */
    private function connectRefusalDsn(string $failed, string $originalId, string $remoteMta): string
    {
        $b = '4ABCD1234.1760069523/mail.digital-xorazm.uz';

        return implode("\r\n", [
            'Return-Path: <>',
            'Date: Sat, 10 Oct 2026 09:12:03 +0500 (+05)',
            'From: MAILER-DAEMON@mail.digital-xorazm.uz (Mail Delivery System)',
            'Subject: Undelivered Mail Returned to Sender',
            'To: invest@digital-xorazm.uz',
            'Auto-Submitted: auto-replied',
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status;',
            "\tboundary=\"{$b}\"",
            'Content-Transfer-Encoding: 8bit',
            'Message-Id: <20261010041203.'.Str::random(8).'@mail.digital-xorazm.uz>',
            '',
            'This is a MIME-encapsulated message.',
            '',
            "--{$b}",
            'Content-Description: Notification',
            'Content-Type: text/plain; charset=us-ascii',
            '',
            'This is the mail system at host mail.digital-xorazm.uz.',
            '',
            "I'm sorry to have to inform you that your message could not",
            "be delivered to one or more recipients. It's attached below.",
            '',
            'For further assistance, please send mail to postmaster.',
            '',
            '                   The mail system',
            '',
            "<{$failed}>: host {$remoteMta}[148.163.156.1] refused to",
            '    talk to me: 554 Blocked - see https://ipcheck.proofpoint.com/?ip=89.249.62.68',
            '',
            "--{$b}",
            'Content-Description: Delivery report',
            'Content-Type: message/delivery-status',
            '',
            'Reporting-MTA: dns; mail.digital-xorazm.uz',
            'X-Postfix-Queue-ID: 4ABCD1234',
            'X-Postfix-Sender: rfc822; invest@digital-xorazm.uz',
            'Arrival-Date: Sat, 10 Oct 2026 09:12:01 +0500 (+05)',
            '',
            "Final-Recipient: rfc822; {$failed}",
            "Original-Recipient: rfc822;{$failed}",
            'Action: failed',
            'Status: 5.0.0',
            "Remote-MTA: dns; {$remoteMta}",
            'Diagnostic-Code: smtp; 554 Blocked - see',
            '    https://ipcheck.proofpoint.com/?ip=89.249.62.68',
            '',
            "--{$b}",
            'Content-Description: Undelivered Message Headers',
            'Content-Type: text/rfc822-headers',
            '',
            'Return-Path: <invest@digital-xorazm.uz>',
            'From: Investment team <invest@digital-xorazm.uz>',
            "To: {$failed}",
            "Message-ID: <{$originalId}>",
            'Subject: Delivery center in Khorezm',
            '',
            "--{$b}--",
            '',
        ]);
    }

    public function test_postfix_reports_a_connect_time_554_as_a_policy_block(): void
    {
        $mail = InboundMail::parse($this->connectRefusalDsn('ceo@pp-acme.test', 'orig@invest.test', 'mx0a-00123401.pphosted.com'));

        $this->assertSame('bounce', $mail->kind);
        $this->assertSame('5.0.0', $mail->bounceStatus);
        $this->assertSame('ceo@pp-acme.test', $mail->bounceRecipient);
        $this->assertSame('554 Blocked - see https://ipcheck.proofpoint.com/?ip=89.249.62.68', $mail->bounceDiagnostic);
        $this->assertSame('mx0a-00123401.pphosted.com', $mail->bounceRemoteMta);
        $this->assertTrue($mail->isPolicyBlock(), 'refused in the greeting: our server, not the address');
        $this->assertFalse($mail->isAddressBounce());
    }

    public function test_a_connect_time_554_holds_the_proofpoint_family_and_keeps_the_contact(): void
    {
        // 2026-10-10: Proofpoint answers "554 Blocked" at connect, before any recipient is named.
        [$first, $second] = $this->sentSeries('pp-'.Str::lower(Str::random(8)).'.test');

        $this->process($this->connectRefusalDsn($first->contact->email, $first->message_id_header, 'mx0b-00123401.pphosted.com'));

        $letter = $first->fresh();
        $this->assertSame(Message::APPROVED, $letter->status, 'back in the queue');
        $this->assertSame('policy_block:5.0.0', $letter->last_error);
        $contact = $first->contact->fresh();
        $this->assertSame('verified', $contact->email_status, 'not a dead address');
        $this->assertNull($contact->unsubscribed_at);
        $this->assertFalse((bool) $contact->do_not_contact);
        $this->assertFalse(Suppression::query()->where('email', $first->contact->email)->exists(), 'not suppressed');
        $this->assertSame(Message::APPROVED, $second->fresh()->status, 'the series goes on');
        $this->assertArrayHasKey('pphosted.com', app(ProviderHolds::class)->active(now()));
        $this->assertTrue(app(RecipientProvider::class)->isHeld('ceo@ppe-other.test'), 'Proofpoint Essentials customers wait too');
        $this->assertFalse(app(RecipientProvider::class)->isHeld('ceo@ms-other.test'));
    }

    public function test_a_refusal_by_a_backup_mx_holds_the_provider_that_refused(): void
    {
        // The DSN names the host that refused; when it is one of the domain's MX hosts, that host's provider is held.
        $this->app->instance(Dns::class, new class extends Dns
        {
            public function mx(string $domain): array
            {
                return ['mx1-us1.ppe-hosted.com', $domain.'.mail.protection.outlook.com'];
            }
        });
        [$first] = $this->sentSeries();

        $this->process($this->connectRefusalDsn($first->contact->email, $first->message_id_header, $first->contact->company->domain.'.mail.protection.outlook.com'));

        $this->assertSame(['outlook.com'], array_keys(app(ProviderHolds::class)->active(now())));
    }

    public function test_a_refusing_host_outside_the_domains_mx_is_not_trusted_for_the_provider(): void
    {
        [$first] = $this->sentSeries('pp-'.Str::lower(Str::random(8)).'.test');

        $this->process($this->connectRefusalDsn($first->contact->email, $first->message_id_header, 'relay.somewhere-else.test'));

        $this->assertSame(['pphosted.com'], array_keys(app(ProviderHolds::class)->active(now())), 'the MX-based provider');
    }

    public function test_high_rate_of_dead_addresses_opens_the_breaker(): void
    {
        $letters = collect(range(1, 40))->map(fn () => $this->sentSeries()[0]);

        foreach ($letters->take(4) as $letter) {
            $this->process($this->dsn($letter->contact->email, '5.1.1', $letter->message_id_header));
        }
        $this->assertNull(app(SendControl::class)->stopReason(), '4 of 40 (10%) is still tolerated');

        $fifth = $letters->get(4);
        $this->process($this->dsn($fifth->contact->email, '5.1.1', $fifth->message_id_header));
        $this->assertSame(SendControl::BREAKER, app(SendControl::class)->stopReason());
    }

    public function test_letters_taken_back_as_undelivered_do_not_dilute_the_dead_address_rate(): void
    {
        $letters = collect(range(1, 40))->map(fn () => $this->sentSeries()[0]);
        // 60 letters the mail server never delivered (outreach:reconcile-undelivered keeps their sent_at), sent last.
        $contact = $letters->first()->contact;
        foreach (range(1, 60) as $i) {
            $this->draft($contact, ['series_id' => (string) Str::uuid(), 'status' => Message::CANCELLED])
                ->forceFill(['last_error' => TakenBack::UNDELIVERED, 'sent_at' => now()->addMinutes($i)])->save();
        }

        foreach ($letters->take(5) as $letter) {
            $this->process($this->dsn($letter->contact->email, '5.1.1', $letter->message_id_header));
        }

        $this->assertSame(SendControl::BREAKER, app(SendControl::class)->stopReason(), '5 of the 40 letters that went out (12.5%)');
    }

    public function test_rejections_that_are_not_dead_addresses_never_stop_sending(): void
    {
        $letters = collect(range(1, 40))->map(fn () => $this->sentSeries()[0]);

        foreach ($letters->take(10) as $letter) {   // e.g. Microsoft 365 "5.4.1 Access denied" on a group mailbox
            $this->process($this->dsn($letter->contact->email, '5.4.1', $letter->message_id_header));
        }

        $this->assertNull(app(SendControl::class)->stopReason());
        $this->assertSame(Message::BOUNCED, $letters->first()->fresh()->status, 'set aside');
    }
}
