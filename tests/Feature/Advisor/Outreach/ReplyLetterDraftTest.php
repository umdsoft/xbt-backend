<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\McpToken;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Suppression;
use App\Domains\Advisor\Outreach\Services\McpTokenService;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/**
 * Reply letters drafted by Claude through MCP (owner design 2026-10-13): which replies need an answer, the draft
 * itself, replacing it, and every refusal (unanswerable reply, signature, placeholder, unknown link, approved answer).
 */
class ReplyLetterDraftTest extends OutreachTestCase
{
    use ReplyLetterFixtures;

    private const URL = '/api/mcp/outreach';

    private User $owner;

    private string $token;

    private string $tokenId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->viloyat();
        $issued = app(McpTokenService::class)->issue(Actor::ui($this->owner), 'test');
        $this->token = $issued['plain_text'];
        $this->tokenId = McpToken::query()->where('user_id', $this->owner->id)->firstOrFail()->id;
        RateLimiter::clear('outreach-mcp-w:'.$this->owner->id);
        RateLimiter::clear('outreach-mcp-d:'.$this->owner->id.':'.now()->toDateString());
        config(['outreach.send.identity' => ['name' => 'Umid Testov', 'title' => 'Advisor to the Governor', 'organization' => 'Khorezm Regional Government', 'address' => 'Urgench']]);
    }

    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json, text/event-stream'])
            ->postJson(self::URL, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    }

    /** @return array{error: bool, data: array<string, mixed>} */
    private function tool(string $tool, array $args = []): array
    {
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $args])->assertOk()->json('result');
        $text = $result['content'][0]['text'] ?? '';

        return ['error' => (bool) ($result['isError'] ?? false), 'data' => json_decode($text, true) ?? ['raw' => $text]];
    }

    private function ok(string $tool, array $args = []): array
    {
        $r = $this->tool($tool, $args);
        $this->assertFalse($r['error'], $tool.': '.json_encode($r['data']));

        return $r['data'];
    }

    private function refused(string $tool, array $args = []): array
    {
        $r = $this->tool($tool, $args);
        $this->assertTrue($r['error'], $tool.' should fail: '.json_encode($r['data']));

        return $r['data'];
    }

    /** @return array<int, string> ids of the replies list_replies(needs_answer=true) returns among $mine */
    private function needingAnswer(array $mine): array
    {
        $listed = collect($this->ok('list_replies', ['needs_answer' => true, 'limit' => 50])['replies'])->pluck('id');

        return array_values(array_filter($mine, fn (string $id): bool => $listed->contains($id)));
    }

    public function test_claude_drafts_an_answer_in_the_thread_and_it_waits_for_a_person(): void
    {
        $reply = $this->repliedLead($this->owner);

        $data = $this->ok('draft_reply_letter', ['reply_id' => $reply->id, 'body' => self::ANSWER]);

        $letter = $this->answerOf($reply);
        $this->assertNotNull($letter);
        $this->assertSame($letter->id, $data['letter']['id']);
        $this->assertSame('reply', $letter->letter_kind);
        $this->assertSame(Message::DRAFT, $letter->status);
        $this->assertSame('Re: '.self::FIRST_SUBJECT, $letter->subject, 'one "Re:", never "Re: RE:"');
        $this->assertSame(self::ANSWER, $letter->body);
        $this->assertSame($reply->contact_id, $letter->contact_id);
        $this->assertSame('claude', $letter->drafted_by);
        $this->assertNull($letter->series_id);
        $this->assertTrue(AuditEntry::query()->where('action', 'reply_letter.drafted')->where('entity_id', $letter->id)
            ->where('actor', 'claude')->where('mcp_token_id', $this->tokenId)->exists());

        // Not part of the cold approval queue.
        $this->assertNotContains($letter->id, collect($this->ok('list_approvals', ['limit' => 100])['messages'])->pluck('id'));

        // list_replies shows the draft on the reply and no longer offers it for an answer.
        $row = collect($this->ok('list_replies', ['company_id' => $reply->company_id])['replies'])->firstWhere('id', $reply->id);
        $this->assertSame('draft', $row['answer']['state']);
        $this->assertSame($letter->id, $row['answer']['letter']['id']);
        $this->assertSame([], $this->needingAnswer([$reply->id]));
    }

    public function test_only_real_unanswered_replies_need_an_answer(): void
    {
        $interested = $this->repliedLead($this->owner);
        $later = $this->repliedLead($this->owner, reply: ['classification' => 'later']);
        $unclassified = $this->repliedLead($this->owner, reply: ['classification' => null]);
        $other = $this->repliedLead($this->owner, reply: ['classification' => 'other']);
        $declined = $this->repliedLead($this->owner, reply: ['classification' => 'declined']);
        $auto = $this->repliedLead($this->owner, reply: ['kind' => 'auto_reply', 'classification' => 'auto_reply']);
        $bounce = $this->repliedLead($this->owner, reply: ['kind' => 'bounce', 'classification' => 'bounce']);
        $handled = $this->repliedLead($this->owner, reply: ['handled_at' => now()]);
        $blocked = $this->repliedLead($this->owner, ['stage' => Stage::CLOSED_DECLINED]);
        $drafted = $this->repliedLead($this->owner);
        $this->ok('draft_reply_letter', ['reply_id' => $drafted->id, 'body' => self::ANSWER]);

        $all = [$interested, $later, $unclassified, $other, $declined, $auto, $bounce, $handled, $blocked, $drafted];
        $this->assertSame(
            [$interested->id, $later->id, $unclassified->id, $other->id],
            $this->needingAnswer(array_map(fn ($r) => $r->id, $all)),
        );
    }

    public function test_a_new_draft_replaces_the_old_one_and_the_old_text_stays_in_the_audit(): void
    {
        $reply = $this->repliedLead($this->owner);
        $first = $this->ok('draft_reply_letter', ['reply_id' => $reply->id, 'body' => self::ANSWER])['letter'];

        $second = $this->ok('draft_reply_letter', [
            'reply_id' => $reply->id,
            'subject' => 'Re: Re: '.self::FIRST_SUBJECT,
            'body' => "Dear Jane,\n\nThank you. Could you tell us which week suits you for a call?\n\nKind regards,",
        ])['letter'];

        $this->assertSame($first['id'], $second['id'], 'one draft per reply, replaced in place');
        $this->assertSame(1, Message::query()->where('reply_id', $reply->id)->count());
        $letter = $this->answerOf($reply);
        $this->assertSame('Re: '.self::FIRST_SUBJECT, $letter->subject);
        $this->assertStringContainsString('which week', $letter->body);

        $audit = AuditEntry::query()->where('action', 'reply_letter.redrafted')->where('entity_id', $letter->id)->firstOrFail();
        $this->assertSame(self::ANSWER, $audit->payload_json['previous_body'] ?? null);
    }

    public function test_replies_that_must_not_be_answered_are_refused(): void
    {
        config(['outreach.blocked_countries' => ['XB']]);
        $this->country('XB');

        $cases = [
            'declined' => $this->repliedLead($this->owner, reply: ['classification' => 'declined']),
            'unsubscribe' => $this->repliedLead($this->owner, reply: ['kind' => 'unsubscribe', 'classification' => 'unsubscribe']),
            'auto_reply' => $this->repliedLead($this->owner, reply: ['kind' => 'auto_reply', 'classification' => 'auto_reply']),
            'blocked_country' => $this->repliedLead($this->owner, ['country_code' => 'XB']),
            'sanctions_hit' => $this->repliedLead($this->owner, ['sanctions_status' => 'hit']),
            'unsubscribed_contact' => $this->repliedLead($this->owner, contact: ['unsubscribed_at' => now()]),
        ];
        $suppressed = $this->repliedLead($this->owner);
        Suppression::query()->create(['email' => strtolower($this->contactOf($suppressed)->email), 'reason' => 'unsubscribed']);
        $cases['suppressed'] = $suppressed;

        foreach ($cases as $case => $reply) {
            $error = $this->refused('draft_reply_letter', ['reply_id' => $reply->id, 'body' => self::ANSWER]);
            $this->assertSame('not_draftable', $error['reason'], $case);
            $this->assertNull($this->answerOf($reply), $case);
        }
    }

    public function test_signatures_placeholders_and_new_links_are_refused(): void
    {
        $reply = $this->repliedLead($this->owner);
        foreach ([
            "Dear Jane,\n\nThank you, we are glad to talk next week.\n\nKind regards,\nUmid Testov\nAdvisor to the Governor",
            "Dear Jane,\n\nThank you, we are glad to talk next week.\n\nBest regards,\nUmid",
            "Dear {first_name},\n\nThank you, we are glad to talk next week.\n\nKind regards,",
            "Dear Jane,\n\nWould [DAY] at [TIME] suit you for a call?\n\nKind regards,",
            "Dear Jane,\n\nPlease book a slot at https://calendly.com/someone and we will talk.\n\nKind regards,",
            "Dear Jane,\n\nThank you, we are glad to talk next week.\n\nKind regards,\n--\ninvest@digital-xorazm.uz",
        ] as $body) {
            $error = $this->refused('draft_reply_letter', ['reply_id' => $reply->id, 'body' => $body]);
            $this->assertSame('invalid_input', $error['reason'], $body);
            $this->assertNotEmpty($error['context']['problems'] ?? [], $body);
        }
        $this->assertNull($this->answerOf($reply));

        // A link our letters already used is fine.
        $this->ok('draft_reply_letter', ['reply_id' => $reply->id, 'body' => "Dear Jane,\n\nThe details are on ".self::PORTAL." as before. Would Tuesday at 10:00 suit you?\n\nKind regards,"]);
    }

    public function test_claude_may_reuse_a_link_the_other_side_sent_but_not_invent_one(): void
    {
        $reply = $this->repliedLead($this->owner);
        $reply->forceFill(['body_text' => 'Happy to talk. Join us here: https://teams.microsoft.com/l/meetup-join/abc123 on Thursday.'])->save();

        $invented = "Dear Jane,\n\nPlease join https://meet.google.com/aaa-bbbb-ccc on Thursday.\n\nKind regards,";
        $error = $this->refused('draft_reply_letter', ['reply_id' => $reply->id, 'body' => $invented]);
        $this->assertContains('link_not_used_before', $error['context']['problems'] ?? []);

        $this->ok('draft_reply_letter', ['reply_id' => $reply->id, 'body' => "Dear Jane,\n\nThank you, we will join https://teams.microsoft.com/l/meetup-join/abc123 on Thursday.\n\nKind regards,"]);
    }

    public function test_update_draft_cannot_bypass_the_reply_letter_rules(): void
    {
        $reply = $this->repliedLead($this->owner);
        $this->ok('draft_reply_letter', ['reply_id' => $reply->id, 'body' => self::ANSWER]);
        $letter = $this->answerOf($reply);

        $error = $this->refused('update_draft', ['message_id' => $letter->id, 'body' => self::ANSWER."\nUmid Testov"]);

        $this->assertSame('not_editable', $error['reason']);
        $this->assertSame(self::ANSWER, $letter->fresh()->body);
    }

    public function test_an_approved_answer_cannot_be_replaced_and_a_sent_one_closes_the_reply(): void
    {
        $reply = $this->repliedLead($this->owner);
        $this->ok('draft_reply_letter', ['reply_id' => $reply->id, 'body' => self::ANSWER]);
        $letter = $this->answerOf($reply);
        $letter->forceFill(['status' => Message::APPROVED, 'approved_by_user_id' => $this->owner->id, 'approved_at' => now()])->save();

        $this->assertSame('not_draftable', $this->refused('draft_reply_letter', ['reply_id' => $reply->id, 'body' => self::ANSWER.' '])['reason']);
        $this->assertSame(Message::APPROVED, $letter->fresh()->status);

        $letter->forceFill(['status' => Message::SENT, 'sent_at' => now()])->save();
        $this->assertSame('not_draftable', $this->refused('draft_reply_letter', ['reply_id' => $reply->id, 'body' => self::ANSWER])['reason']);
    }

    public function test_claude_never_overwrites_a_draft_a_person_wrote(): void
    {
        $reply = $this->repliedLead($this->owner);
        $this->actingAs($this->owner, 'sanctum')->postJson('/api/advisor/outreach/replies/'.$reply->id.'/answer/write', ['body' => self::ANSWER])->assertOk();

        $error = $this->refused('draft_reply_letter', ['reply_id' => $reply->id, 'body' => "Dear Jane,\n\nA different answer from Claude about a call next week.\n\nKind regards,"]);

        $this->assertSame('not_draftable', $error['reason']);
        $this->assertSame('person_draft', $error['context']['check'] ?? null);
        $this->assertSame(self::ANSWER, $this->answerOf($reply)->body);

        // Once the person cancels it, Claude may draft again; and Claude may replace its own draft.
        $this->actingAs($this->owner, 'sanctum')->postJson('/api/advisor/outreach/replies/'.$reply->id.'/answer/cancel')->assertOk();
        $this->ok('draft_reply_letter', ['reply_id' => $reply->id, 'body' => self::ANSWER]);
        $this->ok('draft_reply_letter', ['reply_id' => $reply->id, 'body' => "Dear Jane,\n\nThank you. Would Thursday at 10:00 your time suit you?\n\nKind regards,"]);
    }

    public function test_list_replies_reads_given_replies_even_with_a_draft(): void
    {
        $reply = $this->repliedLead($this->owner);
        $other = $this->repliedLead($this->owner);
        $this->ok('draft_reply_letter', ['reply_id' => $reply->id, 'body' => self::ANSWER]);

        $rows = collect($this->ok('list_replies', ['ids' => [$reply->id]])['replies']);

        $this->assertSame([$reply->id], $rows->pluck('id')->all());
        $this->assertSame('draft', $rows->first()['answer']['state']);
        $this->assertNotContains($other->id, $rows->pluck('id'));
    }
}
