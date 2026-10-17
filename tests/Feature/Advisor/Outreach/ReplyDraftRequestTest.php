<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Services\McpTokenService;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Support\AdvisorAccess;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/**
 * «AI билан жавоб тайёрлаш» (owner request 2026-10-13): a person asks, Claude on the office PC polls a cheap REST
 * endpoint with its MCP token, takes the request, drafts reply letters over MCP and finishes the request.
 */
class ReplyDraftRequestTest extends OutreachTestCase
{
    use ReplyLetterFixtures;

    private const BASE = '/api/advisor/outreach';

    private const AGENT = '/api/outreach/agent/reply-draft-request';

    private const MCP = '/api/mcp/outreach';

    private User $approver;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-13 09:00:00', 'UTC'));
        DB::connection('advisor')->table('outreach_send_state')->where('key', 'reply_draft_request')->delete();
        $this->approver = $this->viloyat();
        $this->token = app(McpTokenService::class)->issue(Actor::ui($this->approver), 'pc')['plain_text'];
        RateLimiter::clear('outreach-mcp-w:'.$this->approver->id);
        RateLimiter::clear('outreach-mcp-d:'.$this->approver->id.':'.now()->toDateString());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ask(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->approver, 'sanctum')->postJson(self::BASE.'/replies/draft-request');
    }

    private function requestState(): TestResponse
    {
        return $this->actingAs($this->approver, 'sanctum')->getJson(self::BASE.'/replies/draft-request');
    }

    private function agent(string $method, string $path = '', ?string $token = null): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->token)])->json($method, self::AGENT.$path);
    }

    /** @return array{error: bool, data: array<string, mixed>} */
    private function tool(string $name, array $args): array
    {
        $result = $this->withHeaders(['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json, text/event-stream'])
            ->postJson(self::MCP, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args]])
            ->assertOk()->json('result');

        return ['error' => (bool) ($result['isError'] ?? false), 'data' => json_decode($result['content'][0]['text'] ?? '', true) ?? []];
    }

    public function test_a_request_is_recorded_once_and_a_second_click_returns_it(): void
    {
        $this->repliedLead($this->approver);
        $this->requestState()->assertOk()->assertJsonPath('request', null);

        $first = $this->ask()->assertOk()->assertJsonPath('request.status', 'pending')
            ->assertJsonPath('request.requested_by', $this->approver->id)->json('request');
        $this->assertGreaterThanOrEqual(1, $this->requestState()->json('needs_answer'));

        Carbon::setTestNow(now()->addMinute());
        $this->ask()->assertOk()->assertJsonPath('request.id', $first['id'])->assertJsonPath('request.requested_at', $first['requested_at']);

        $this->assertSame(1, AuditEntry::query()->where('action', 'reply_drafts.requested')->where('entity_id', $first['id'])->count());
    }

    public function test_only_an_approver_may_ask(): void
    {
        $this->ask($this->tuman())->assertForbidden();
        $this->requestState()->assertJsonPath('request', null);
    }

    public function test_the_pc_polls_takes_once_and_claude_finishes_over_mcp(): void
    {
        $this->agent('GET')->assertOk()->assertJsonPath('pending', false)->assertJsonPath('id', null);

        $id = $this->ask()->json('request.id');
        $this->agent('GET')->assertOk()->assertJsonPath('pending', true)->assertJsonPath('id', $id)
            ->assertJsonStructure(['pending', 'id', 'needs_answer_count']);

        $this->agent('POST', '/take')->assertOk()->assertJsonPath('request.status', 'picked');
        $this->agent('POST', '/take')->assertStatus(409)->assertJsonPath('status', 'picked');
        $this->agent('GET')->assertJsonPath('pending', false);
        $this->requestState()->assertJsonPath('request.status', 'picked');
        // Picked: a click returns it, it does not start another.
        $this->ask()->assertJsonPath('request.id', $id)->assertJsonPath('request.status', 'picked');

        $done = $this->tool('finish_reply_draft_request', ['id' => $id, 'drafted' => 3, 'skipped' => 1, 'note' => 'One reply needs a person.']);
        $this->assertFalse($done['error'], json_encode($done['data']));
        $this->requestState()->assertJsonPath('request.status', 'done')->assertJsonPath('request.drafted', 3)
            ->assertJsonPath('request.skipped', 1)->assertJsonPath('request.note', 'One reply needs a person.');
        $this->assertTrue(AuditEntry::query()->where('action', 'reply_drafts.finished')->where('entity_id', $id)->where('actor', 'claude')->exists());
        $this->assertTrue(AuditEntry::query()->where('action', 'reply_drafts.picked')->where('entity_id', $id)->exists());

        // Finished: finishing again is refused, and a new click opens a new request.
        $this->assertTrue($this->tool('finish_reply_draft_request', ['id' => $id, 'drafted' => 0, 'skipped' => 0])['error']);
        $this->assertNotSame($id, $this->ask()->assertJsonPath('request.status', 'pending')->json('request.id'));
    }

    public function test_a_request_picked_long_ago_turns_stale_and_may_be_asked_again(): void
    {
        $id = $this->ask()->json('request.id');
        $this->agent('POST', '/take')->assertOk();

        Carbon::setTestNow(now()->addMinutes(29));
        $this->requestState()->assertJsonPath('request.status', 'picked');

        Carbon::setTestNow(now()->addMinutes(2));
        $this->requestState()->assertJsonPath('request.status', 'stale');
        $this->agent('POST', '/take')->assertStatus(409);

        $again = $this->ask()->assertOk()->assertJsonPath('request.status', 'pending')->json('request.id');
        $this->assertNotSame($id, $again);
    }

    public function test_the_poll_endpoint_needs_a_valid_mcp_token_of_an_approver(): void
    {
        $this->ask();
        $this->agent('GET', '', 'omcp_not-a-token')->assertUnauthorized();
        $this->getJson(self::AGENT)->assertUnauthorized();
        $this->actingAs($this->approver, 'sanctum')->getJson(self::AGENT)->assertUnauthorized();   // no session/Sanctum here

        // A token owner who may use MCP but not approve.
        $this->app->instance(AdvisorAccess::class, new class extends AdvisorAccess
        {
            public function can(User $user, string $permission): bool
            {
                return $permission !== 'outreach.approve' && parent::can($user, $permission);
            }
        });
        $this->agent('GET')->assertForbidden();
        $this->agent('POST', '/take')->assertForbidden();
        $this->requestState()->assertForbidden();
    }

    // ── Scoped to replies («AI билан ёзиш» on one reply, owner request 2026-10-17) ─────────────────────────────

    private function askFor(string $replyId): TestResponse
    {
        return $this->actingAs($this->approver, 'sanctum')->postJson(self::BASE.'/replies/draft-request', ['reply_id' => $replyId]);
    }

    private function stateFor(string $replyId): ?string
    {
        return $this->actingAs($this->approver, 'sanctum')->getJson(self::BASE.'/replies/draft-request?reply_id='.$replyId)
            ->assertOk()->json('reply_status');
    }

    public function test_requests_for_single_replies_merge_and_the_pc_gets_their_ids(): void
    {
        $a = $this->repliedLead($this->approver);
        $b = $this->repliedLead($this->approver);
        $c = $this->repliedLead($this->approver);

        $id = $this->askFor($a->id)->assertOk()->assertJsonPath('request.reply_ids', [$a->id])->json('request.id');
        $this->askFor($b->id)->assertOk()->assertJsonPath('request.id', $id)->assertJsonPath('request.reply_ids', [$a->id, $b->id]);

        $this->assertSame('pending', $this->stateFor($a->id));
        $this->assertNull($this->stateFor($c->id));
        $this->agent('GET')->assertOk()->assertJsonPath('pending', true)->assertJsonPath('reply_ids', [$a->id, $b->id]);

        $this->agent('POST', '/take')->assertOk()->assertJsonPath('request.reply_ids', [$a->id, $b->id]);
        $this->assertSame('picked', $this->stateFor($b->id));

        // A reply asked for while Claude writes is queued, never lost: the PC takes it after the finish.
        $this->askFor($c->id)->assertOk();
        $this->assertSame('pending', $this->stateFor($c->id));
        $this->agent('GET')->assertJsonPath('pending', false);
        $this->assertFalse($this->tool('finish_reply_draft_request', ['id' => $id, 'drafted' => 2, 'skipped' => 0])['error']);
        $this->agent('GET')->assertJsonPath('pending', true)->assertJsonPath('reply_ids', [$c->id]);
        $this->assertNull($this->stateFor($a->id), 'done for a');
    }

    public function test_an_all_request_covers_single_ones_and_a_single_one_never_narrows_it(): void
    {
        $a = $this->repliedLead($this->approver);

        $this->askFor($a->id);
        $this->ask()->assertOk()->assertJsonPath('request.reply_ids', null);   // all replaces the scope
        $this->askFor($a->id)->assertOk()->assertJsonPath('request.reply_ids', null);
        $this->agent('GET')->assertJsonPath('reply_ids', null);
        $this->assertSame('pending', $this->stateFor($a->id));

        // While an all-request is being written, a single reply asked for again waits in the queue.
        $id = $this->agent('POST', '/take')->json('request.id');
        $this->askFor($a->id)->assertOk();
        $this->assertSame('picked', $this->stateFor($a->id));
        $this->tool('finish_reply_draft_request', ['id' => $id, 'drafted' => 1, 'skipped' => 0]);
        $this->agent('GET')->assertJsonPath('pending', true)->assertJsonPath('reply_ids', [$a->id]);
    }

    public function test_a_scoped_request_is_for_a_reply_the_approver_may_act_on(): void
    {
        $this->askFor('00000000-0000-0000-0000-000000000000')->assertNotFound();
        $this->actingAs($this->approver, 'sanctum')->postJson(self::BASE.'/replies/draft-request', ['reply_id' => 'nope'])->assertStatus(422);
    }
}
