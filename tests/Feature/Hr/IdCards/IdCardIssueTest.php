<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Models\IdCardEvent;

class IdCardIssueTest extends IdCardTestCase
{
    public function test_issue_creates_card_with_snapshot_number_and_verify_url(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto();

        $response = $this->postJson($this->url("employees/{$employee->id}/id-cards"), ['validity_years' => 5]);

        $response->assertCreated()->assertJsonStructure(['message', 'card' => [
            'id', 'employee_id', 'card_number', 'issued_at', 'expires_at', 'status', 'effective_status',
            'revoked_at', 'revoke_reason', 'snap_last_name', 'snap_first_name', 'snap_middle_name',
            'snap_position', 'snap_department', 'snap_organization', 'verify_url', 'photo_url',
            'printed_count', 'last_printed_at', 'created_at',
        ]]);

        $card = $response->json('card');
        $this->assertMatchesRegularExpression('/^XVH-\d{5}$/', $card['card_number']);
        $this->assertSame('active', $card['status']);
        $this->assertSame('active', $card['effective_status']);
        $this->assertSame(today()->format('Y-m-d'), $card['issued_at']);
        $this->assertSame(today()->addYears(5)->format('Y-m-d'), $card['expires_at']);
        $this->assertSame('Синовов', $card['snap_last_name']);
        $this->assertSame('Тест', $card['snap_first_name']);
        $this->assertSame('Эдуардович', $card['snap_middle_name']);
        $this->assertSame('бош мутахассис', $card['snap_position']);
        $this->assertSame($this->childA->name_cyr, $card['snap_department']);
        $this->assertSame($this->rootA->name_cyr, $card['snap_organization']); // settings yo'q -> hokimlik nomi
        $this->assertSame("/api/hr/employees/{$employee->id}/photo", $card['photo_url']);
        $this->assertSame(0, $card['printed_count']);

        $token = IdCard::withoutGlobalScopes()->findOrFail($card['id'])->verify_token;
        $this->assertSame(43, strlen($token));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        $this->assertSame(rtrim(config('hr.id_card.verify_base_url'), '/').'/'.$token, $card['verify_url']);
        $this->assertStringNotContainsString($employee->id, $card['verify_url']);

        $this->assertDatabaseHas('employee_id_card_events', ['card_id' => $card['id'], 'action' => IdCardEvent::ACTION_ISSUED], 'hr');
    }

    public function test_default_validity_comes_from_settings(): void
    {
        $this->asAdmin($this->rootA);
        $this->postJson($this->url('id-card-settings'), ['validity_years' => 2, 'organization_title' => 'Тест ташкилот'])->assertOk();
        $employee = $this->employeeWithPhoto();

        $card = $this->issueCard($employee);

        $this->assertSame(today()->addYears(2)->format('Y-m-d'), $card['expires_at']);
        $this->assertSame('Тест ташкилот', $card['snap_organization']);
    }

    public function test_card_numbers_are_sequential_and_unique(): void
    {
        $this->asAdmin($this->rootA);
        $a = $this->issueCard($this->employeeWithPhoto());
        $b = $this->issueCard($this->employeeWithPhoto());

        $this->assertNotSame($a['card_number'], $b['card_number']);
        $this->assertSame((int) substr($a['card_number'], 4) + 1, (int) substr($b['card_number'], 4));
    }

    public function test_issue_without_photo_is_422(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto(attrs: ['photo_path' => null]);

        $this->postJson($this->url("employees/{$employee->id}/id-cards"))
            ->assertStatus(422)
            ->assertJsonValidationErrors('photo');
        $this->assertDatabaseMissing('employee_id_cards', ['employee_id' => $employee->id], 'hr');
    }

    public function test_issue_for_archived_employee_is_422(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto();
        $employee->delete();

        $this->postJson($this->url("employees/{$employee->id}/id-cards"))->assertStatus(422);
        $this->assertDatabaseMissing('employee_id_cards', ['employee_id' => $employee->id], 'hr');
    }

    public function test_validity_years_out_of_range_is_422(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto();

        $this->postJson($this->url("employees/{$employee->id}/id-cards"), ['validity_years' => 11])
            ->assertStatus(422)->assertJsonValidationErrors('validity_years');
        $this->postJson($this->url("employees/{$employee->id}/id-cards"), ['validity_years' => 0])
            ->assertStatus(422);
    }

    public function test_reissue_revokes_previous_and_records_reissued_event(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto();
        $first = $this->issueCard($employee);
        $second = $this->issueCard($employee);

        $this->assertNotSame($first['id'], $second['id']);
        $old = IdCard::withoutGlobalScopes()->findOrFail($first['id']);
        $this->assertSame('revoked', $old->status);
        $this->assertSame('Қайта берилди', $old->revoke_reason);
        $this->assertNotNull($old->revoked_at);
        $this->assertSame(1, IdCard::withoutGlobalScopes()->where('employee_id', $employee->id)->where('status', 'active')->count());
        $this->assertDatabaseHas('employee_id_card_events', ['card_id' => $first['id'], 'action' => IdCardEvent::ACTION_REISSUED], 'hr');
        $this->assertDatabaseHas('employee_id_card_events', ['card_id' => $second['id'], 'action' => IdCardEvent::ACTION_ISSUED], 'hr');
    }

    public function test_employee_cards_listed_newest_first(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto();
        $this->issueCard($employee);
        $second = $this->issueCard($employee);

        $cards = $this->getJson($this->url("employees/{$employee->id}/id-cards"))->assertOk()->json('cards');

        $this->assertCount(2, $cards);
        $this->assertSame($second['id'], $cards[0]['id']);
    }

    public function test_cannot_issue_for_employee_of_other_tenant(): void
    {
        $this->asAdmin($this->rootA);
        $foreign = $this->employeeWithPhoto($this->rootB);

        $this->withTenantScopeActive(function () use ($foreign) {
            $this->postJson($this->url("employees/{$foreign->id}/id-cards"))->assertNotFound();
        });
        $this->assertDatabaseMissing('employee_id_cards', ['employee_id' => $foreign->id], 'hr');
    }
}
