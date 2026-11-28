<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Models\IdCardSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class IdCardReviewFixesTest extends IdCardTestCase
{
    public function test_public_verify_routes_use_named_limiter_not_shared_numeric_one(): void
    {
        foreach (['api.public.id-cards.verify', 'api.public.id-cards.verify.photo'] as $name) {
            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();
            $this->assertContains('throttle:idcard-verify', $middleware);
            $this->assertNotContains('throttle:30,1', $middleware);
        }
    }

    public function test_verify_hits_do_not_consume_login_limiter(): void
    {
        RateLimiter::clear('idcard-verify|127.0.0.1');
        for ($i = 0; $i < 40; $i++) {
            $this->getJson('/api/public/id-cards/verify/'.str_repeat('a', 43))->assertStatus(404);
        }

        $this->postJson('/api/login', ['login' => 'nobody', 'email' => 'nobody@example.test', 'password' => 'x'])
            ->assertStatus(422);
    }

    public function test_archiving_employee_revokes_active_card_and_restore_does_not_reactivate(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto();
        $card = $this->issueCard($employee);

        $this->deleteJson($this->url("employees/{$employee->id}"))->assertOk();

        $row = DB::connection('hr')->table('employee_id_cards')->where('id', $card['id'])->first();
        $this->assertSame('revoked', $row->status);
        $this->assertSame('Ходим архивланди', $row->revoke_reason);
        $this->assertNotNull($row->revoked_at);
        $this->assertSame(1, DB::connection('hr')->table('employee_id_card_events')
            ->where('card_id', $card['id'])->where('action', 'revoked')->count());

        $this->postJson($this->url("employees/{$employee->id}/restore"))->assertOk();

        $this->assertSame('revoked', IdCard::query()->whereKey($card['id'])->value('status'));
        $this->getJson($this->url("employees/{$employee->id}/id-cards"))
            ->assertOk()->assertJsonPath('cards.0.effective_status', 'revoked');
    }

    public function test_effective_status_is_revoked_when_employee_is_trashed(): void
    {
        $employee = $this->employeeWithPhoto();
        $card = $this->insertCard($employee);
        $employee->delete();

        $this->assertSame('revoked', $card->fresh()->effectiveStatus());
    }

    public function test_printing_expired_card_is_422(): void
    {
        $this->asAdmin($this->rootA);
        $card = $this->insertCard($this->employeeWithPhoto(), ['issued_at' => today()->subYears(4), 'expires_at' => today()->subDay()]);

        $this->postJson($this->url("id-cards/{$card->id}/printed"), [])->assertStatus(422);
        $this->assertSame(0, $card->fresh()->printed_count);
    }

    public function test_printing_card_of_archived_employee_is_422(): void
    {
        $this->asAdmin($this->rootA);
        $employee = $this->employeeWithPhoto();
        $card = $this->insertCard($employee);
        $employee->delete();

        $this->postJson($this->url("id-cards/{$card->id}/printed"), [])->assertStatus(422);
    }

    public function test_first_settings_save_survives_preexisting_row(): void
    {
        $this->asAdmin($this->rootA);
        $this->assertNull(IdCardSetting::query()->where('hokimlik_id', $this->rootA->id)->first());

        $payload = ['organization_title' => 'Тест ташкилот', 'signer_title' => 'Ҳоким', 'signer_name' => 'А. Б.', 'validity_years' => 2];
        $this->putJson($this->url('id-card-settings'), $payload)->assertOk();
        $this->putJson($this->url('id-card-settings'), $payload)->assertOk();

        $this->assertSame(1, IdCardSetting::query()->where('hokimlik_id', $this->rootA->id)->count());
    }
}
