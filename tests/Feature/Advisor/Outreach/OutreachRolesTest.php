<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\Message;
use App\Domains\Advisor\Outreach\Models\Reply;
use App\Domains\Advisor\Outreach\Models\Sender;
use App\Domains\Advisor\Outreach\Support\Stage;
use App\Domains\Advisor\Support\AdvisorAccess;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Owner decisions 2026-10-13:
 *  A. district advisors read every lead's replies and thread (outreach.observe_threads), but act only on their own;
 *  B. the operator district (Shovot) works leads like the viloyat advisor — outreach only, sending controls and MCP
 *     tokens stay viloyat's.
 */
class OutreachRolesTest extends OutreachTestCase
{
    use ReplyLetterFixtures;

    private const BASE = '/api/advisor/outreach';

    private const SHOVOT = '1733230';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['outreach.operator_districts' => [self::SHOVOT]]);
    }

    private function shovotAdvisor(): User
    {
        $district = DB::connection('master')->table('districts')->where('soato_code', self::SHOVOT)->value('id');
        $this->assertNotNull($district, 'Shovot district in master.districts');

        return $this->makeAdvisor('advisor_tuman', 'tuman', (string) $district);
    }

    private function draftAnswer(Reply $reply): Message
    {
        return Message::query()->create([
            'contact_id' => $reply->contact_id, 'reply_id' => $reply->id, 'letter_kind' => 'reply', 'sequence_step' => 0,
            'language' => 'en', 'subject' => 'Re: '.self::FIRST_SUBJECT, 'body' => self::ANSWER, 'status' => Message::DRAFT,
        ]);
    }

    // ── A. read-only threads for district advisors ───────────────────────────

    public function test_a_district_advisor_reads_replies_and_threads_of_every_lead(): void
    {
        $tuman = $this->tuman();
        $foreign = $this->repliedLead($this->viloyat());
        $letter = $this->draftAnswer($foreign);
        $unmatched = Reply::query()->create([
            'kind' => 'reply', 'from_email' => 'stranger@nowhere.test', 'received_at' => now(), 'subject' => 'Hi',
            'body_text' => 'Who are you?', 'imap_message_id' => 'x-'.Str::uuid().'@nowhere.test',
        ]);
        $api = $this->actingAs($tuman, 'sanctum');

        $ids = collect($api->getJson(self::BASE.'/replies?per_page=100')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($foreign->id, $ids);
        $this->assertNotContains($unmatched->id, $ids, 'mail matched to no lead stays with viloyat');

        $api->getJson(self::BASE.'/replies/'.$foreign->id)->assertOk()
            ->assertJsonPath('reply.can_act', false)
            ->assertJsonPath('reply.answer.state', 'draft')
            ->assertJsonPath('reply.answer.letter.id', $letter->id);

        $items = collect($api->getJson(self::BASE.'/companies/'.$foreign->company_id.'/thread')->assertOk()->json('items'));
        $this->assertTrue($items->contains(fn ($i) => $i['type'] === 'reply' && $i['id'] === $foreign->id));
        $this->assertTrue($items->contains(fn ($i) => $i['type'] === 'letter' && $i['id'] === $foreign->message_id));
    }

    public function test_a_district_advisor_cannot_act_on_another_advisors_replies(): void
    {
        $tuman = $this->tuman();
        $foreign = $this->repliedLead($this->viloyat(), reply: ['classification' => null]);
        $letter = $this->draftAnswer($foreign);
        $api = $this->actingAs($tuman, 'sanctum');

        $api->postJson(self::BASE.'/replies/'.$foreign->id.'/classify', ['classification' => 'interested'])->assertNotFound();
        $api->postJson(self::BASE.'/replies/'.$foreign->id.'/handled')->assertNotFound();
        $api->postJson(self::BASE.'/replies/'.$foreign->id.'/answer/cancel')->assertNotFound();
        $api->postJson(self::BASE.'/replies/'.$foreign->id.'/answer/approve', [
            'subject' => $letter->subject, 'body' => $letter->body, 'body_hash' => $letter->body_hash,
        ])->assertForbidden();

        $this->assertNull($foreign->fresh()->classification);
        $this->assertNull($foreign->fresh()->handled_at);
        $this->assertSame(Message::DRAFT, $letter->fresh()->status);

        // «Эътибор талаб» counts only what the advisor may act on.
        $foreign->forceFill(['classification' => 'interested'])->save();
        $ids = collect($api->getJson(self::BASE.'/replies?needs_attention=1&per_page=100')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($foreign->id, $ids);
    }

    public function test_a_district_advisor_still_works_its_own_leads(): void
    {
        $tuman = $this->tuman();
        $own = $this->repliedLead($tuman, reply: ['classification' => null]);
        $api = $this->actingAs($tuman, 'sanctum');

        $api->getJson(self::BASE.'/replies/'.$own->id)->assertOk()->assertJsonPath('reply.can_act', true);
        $api->postJson(self::BASE.'/replies/'.$own->id.'/classify', ['classification' => 'interested'])->assertOk();
        $this->assertSame('interested', $own->fresh()->classification);
        $this->assertContains('outreach.observe_threads', app(AdvisorAccess::class)->permissionsFor($tuman));
    }

    // ── B. the operator district ──────────────────────────────────────────────

    public function test_the_operator_district_gets_outreach_rights_only(): void
    {
        $access = app(AdvisorAccess::class);
        $shovot = $this->shovotAdvisor();
        $plain = $this->tuman();

        $perms = $access->permissionsFor($shovot);
        foreach (['outreach.approve', 'outreach.all', 'outreach.manage', 'outreach.observe_threads'] as $p) {
            $this->assertTrue($access->can($shovot, $p), $p);
        }
        foreach (['outreach.send_admin', 'outreach.mcp', 'kpi.approve', 'rankings.compute', 'oversight.view'] as $p) {
            $this->assertFalse($access->can($shovot, $p), $p);
        }
        $this->assertNotContains('*', $perms);
        $nonOutreach = fn (array $ps): array => array_values(array_filter($ps, fn (string $p): bool => ! str_starts_with($p, 'outreach.')));
        $this->assertSame($nonOutreach($access->permissionsFor($plain)), $nonOutreach($perms));
        $this->assertFalse($access->can($plain, 'outreach.approve'));

        config(['outreach.operator_districts' => []]);
        $this->assertFalse(app(AdvisorAccess::class)->can($this->shovotAdvisor(), 'outreach.approve'), 'no grant without the setting');
    }

    public function test_the_operator_district_works_every_lead_and_approves_letters(): void
    {
        $shovot = $this->shovotAdvisor();
        $other = $this->tuman();
        $lead = $this->company($other, ['tier' => 'B', 'stage' => Stage::VERIFIED]);
        $draft = $this->draft($this->contact($lead));
        $api = $this->actingAs($shovot, 'sanctum');

        $api->getJson(self::BASE.'/companies/'.$lead->id)->assertOk()->assertJsonPath('company.can_edit', true);
        $api->postJson(self::BASE.'/messages/'.$draft->id.'/approve', ['body_hash' => $draft->body_hash])->assertOk();
        $this->assertSame(Message::APPROVED, $draft->fresh()->status);
        $this->assertTrue(AuditEntry::query()->where('action', 'message.approved')->where('entity_id', $draft->id)
            ->where('actor_user_id', $shovot->id)->exists(), 'audited as the Shovot advisor');

        // Another district advisor gets none of it.
        $second = $this->draft($this->contact($this->company($this->viloyat(), ['tier' => 'B'])));
        $this->actingAs($other, 'sanctum')->postJson(self::BASE.'/messages/'.$second->id.'/approve', ['body_hash' => $second->body_hash])->assertForbidden();
    }

    public function test_the_operator_district_approves_and_sends_reply_letters(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 08:00:00', 'UTC'));
        Sender::query()->update(['active' => false]);
        config([
            'mail.mailers.outreach' => ['transport' => 'array'],
            'outreach.send.mode' => 'live',
            'outreach.send.identity' => ['name' => 'Umid Testov', 'title' => 'Advisor', 'organization' => 'Khorezm Regional Government', 'address' => 'Urgench'],
        ]);
        Sender::query()->create(['email' => 'inv'.Str::random(4).'@invest.test', 'mailer' => 'outreach', 'display_name' => 'Invest', 'warmup_started_on' => '2026-09-01', 'daily_cap_max' => 40]);
        $shovot = $this->shovotAdvisor();
        $reply = $this->repliedLead($this->tuman());
        $letter = $this->draftAnswer($reply);

        $this->actingAs($shovot, 'sanctum')->getJson(self::BASE.'/replies/'.$reply->id)->assertOk()->assertJsonPath('reply.can_act', true);
        $this->actingAs($shovot, 'sanctum')->postJson(self::BASE.'/replies/'.$reply->id.'/answer/approve', [
            'subject' => $letter->subject, 'body' => $letter->body, 'body_hash' => $letter->body_hash,
        ])->assertOk()->assertJsonPath('outcome.status', 'sent');
        $this->assertSame(Message::SENT, $letter->fresh()->status);
        Carbon::setTestNow();
    }

    public function test_sending_controls_and_mcp_tokens_stay_with_viloyat(): void
    {
        $api = $this->actingAs($this->shovotAdvisor(), 'sanctum');

        $api->postJson(self::BASE.'/sending/pause', ['reason' => 'x'])->assertForbidden();
        $api->postJson(self::BASE.'/sending/resume')->assertForbidden();
        $api->postJson(self::BASE.'/sending/breaker/reset')->assertForbidden();
        $api->getJson(self::BASE.'/sending')->assertForbidden();
        $api->postJson(self::BASE.'/mcp-tokens', ['name' => 'x'])->assertForbidden();

        $this->actingAs($this->viloyat(), 'sanctum')->postJson(self::BASE.'/sending/pause', ['reason' => 'x'])->assertOk();
    }
}
