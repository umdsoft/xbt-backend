<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\IdCard;
use Illuminate\Support\Facades\DB;

class IdCardManageTest extends IdCardTestCase
{
    public function test_revoke_and_lost_record_status_reason_and_event(): void
    {
        $this->asAdmin($this->rootA);
        $card = $this->issueCard($this->employeeWithPhoto());

        $this->postJson($this->url("id-cards/{$card['id']}/revoke"), ['status' => 'lost', 'reason' => 'Йўқотилди'])
            ->assertOk()
            ->assertJsonPath('card.status', 'lost')
            ->assertJsonPath('card.effective_status', 'lost')
            ->assertJsonPath('card.revoke_reason', 'Йўқотилди');

        $this->assertDatabaseHas('employee_id_card_events', ['card_id' => $card['id'], 'action' => 'revoked'], 'hr');
    }

    public function test_revoke_requires_reason_and_valid_status(): void
    {
        $this->asAdmin($this->rootA);
        $card = $this->issueCard($this->employeeWithPhoto());

        $this->postJson($this->url("id-cards/{$card['id']}/revoke"), ['status' => 'revoked'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson($this->url("id-cards/{$card['id']}/revoke"), ['status' => 'expired', 'reason' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_revoking_twice_is_422_and_new_card_can_be_issued_afterwards(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto();
        $card = $this->issueCard($employee);

        $this->postJson($this->url("id-cards/{$card['id']}/revoke"), ['status' => 'revoked', 'reason' => 'a'])->assertOk();
        $this->postJson($this->url("id-cards/{$card['id']}/revoke"), ['status' => 'revoked', 'reason' => 'b'])->assertStatus(422);

        $this->issueCard($employee);
    }

    public function test_printed_increments_counter_and_records_event(): void
    {
        $this->asAdmin($this->rootA);
        $card = $this->issueCard($this->employeeWithPhoto());

        $this->postJson($this->url("id-cards/{$card['id']}/printed"), [])->assertOk()->assertJsonPath('card.printed_count', 1);
        $second = $this->postJson($this->url("id-cards/{$card['id']}/printed"), [])->assertOk();

        $this->assertSame(2, $second->json('card.printed_count'));
        $this->assertNotNull($second->json('card.last_printed_at'));
        $this->assertSame(2, DB::connection('hr')->table('employee_id_card_events')
            ->where('card_id', $card['id'])->where('action', 'printed')->count());
    }

    public function test_printing_revoked_card_is_422(): void
    {
        $this->asAdmin($this->rootA);
        $card = $this->issueCard($this->employeeWithPhoto());
        $this->postJson($this->url("id-cards/{$card['id']}/revoke"), ['status' => 'revoked', 'reason' => 'a'])->assertOk();

        $this->postJson($this->url("id-cards/{$card['id']}/printed"), [])->assertStatus(422);
    }

    public function test_list_filters_by_effective_status_including_expired(): void
    {
        $this->asAdmin($this->rootA);
        $activeCard = $this->insertCard($this->employeeWithPhoto());
        $expiredCard = $this->insertCard($this->employeeWithPhoto(), ['issued_at' => today()->subYears(4), 'expires_at' => today()->subDay()]);
        $revokedCard = $this->insertCard($this->employeeWithPhoto(), ['status' => 'revoked', 'revoked_at' => now(), 'revoke_reason' => 'x']);
        $lostCard = $this->insertCard($this->employeeWithPhoto(), ['status' => 'lost', 'revoked_at' => now(), 'revoke_reason' => 'x']);

        $ids = fn (string $status) => collect($this->getJson($this->url('id-cards').'&department_id='.$this->childA->id.'&status='.$status)->assertOk()->json('cards.data'))->pluck('id')->all();

        $this->assertSame([$activeCard->id], $ids('active'));
        $this->assertSame([$expiredCard->id], $ids('expired'));
        $this->assertSame([$revokedCard->id], $ids('revoked'));
        $this->assertSame([$lostCard->id], $ids('lost'));

        $all = $this->getJson($this->url('id-cards').'&department_id='.$this->childA->id)->assertOk();
        $this->assertSame(4, $all->json('cards.total'));
        $byId = collect($all->json('cards.data'))->keyBy('id');
        $this->assertSame('expired', $byId[$expiredCard->id]['effective_status']);
        $this->assertSame('active', $byId[$expiredCard->id]['status']); // saqlanmaydi
        $this->assertSame(['id', 'last_name_cyr', 'first_name_cyr', 'middle_name_cyr'], array_keys($byId[$activeCard->id]['employee']));
    }

    public function test_list_search_department_filter_and_per_page_cap(): void
    {
        $this->asAdmin($this->rootA);
        $this->insertCard($this->employeeWithPhoto(), ['snap_last_name' => 'Уникалов']);
        $otherDept = $this->dept('TEST boshqa', $this->rootA->id);
        $this->insertCard($this->employeeWithPhoto(attrs: ['department_id' => $otherDept->id]));

        $bySearch = $this->getJson($this->url('id-cards').'&search=Уникал')->assertOk();
        $this->assertSame(1, $bySearch->json('cards.total'));

        $byDept = $this->getJson($this->url('id-cards').'&department_id='.$otherDept->id)->assertOk();
        $this->assertSame(1, $byDept->json('cards.total'));

        $capped = $this->getJson($this->url('id-cards').'&per_page=500')->assertOk();
        $this->assertSame(100, $capped->json('cards.per_page'));
    }

    public function test_events_endpoint_returns_history(): void
    {
        $this->asAdmin($this->rootA);
        $card = $this->issueCard($this->employeeWithPhoto());
        $this->postJson($this->url("id-cards/{$card['id']}/printed"), [])->assertOk();

        $events = $this->getJson($this->url("id-cards/{$card['id']}/events"))->assertOk()->json('events');

        $this->assertEqualsCanonicalizing(['issued', 'printed'], array_column($events, 'action'));
        $this->assertSame(['action', 'note', 'user_name', 'created_at'], array_keys($events[0]));
    }

    public function test_cards_of_other_tenant_are_not_reachable(): void
    {
        $this->asAdmin($this->rootA);
        $foreign = $this->insertCard($this->employeeWithPhoto($this->rootB));

        $this->withTenantScopeActive(function () use ($foreign) {
            $this->postJson($this->url("id-cards/{$foreign->id}/revoke"), ['status' => 'revoked', 'reason' => 'x'])->assertNotFound();
            $this->assertSame(0, $this->getJson($this->url('id-cards'))->json('cards.total'));
        });
        $this->assertSame('active', IdCard::withoutGlobalScopes()->find($foreign->id)->status);
    }
}
