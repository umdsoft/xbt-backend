<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use App\Domains\Hr\Models\IdCard;
use App\Domains\Hr\Support\Tenant\TenantContext;
use ReflectionProperty;

class IdCardVerifyTest extends IdCardTestCase
{
    public function test_valid_card_returns_public_data_without_pii(): void
    {
        $card = $this->insertCard($this->employeeWithPhoto());

        $this->getJson('/api/public/id-cards/verify/'.$card->verify_token)->assertOk()->assertExactJson([
            'valid' => true,
            'effective_status' => 'active',
            'card_number' => $card->card_number,
            'full_name' => 'Sinovov Test Eduardovich',
            'position' => 'bosh mutaxassis',
            'department' => 'Kadrlar bo‘limi',
            'organization' => 'Xorazm viloyati hokimligi',
            'issued_at' => today()->format('Y-m-d'),
            'expires_at' => today()->addYears(3)->format('Y-m-d'),
            'photo_url' => '/api/public/id-cards/verify/'.$card->verify_token.'/photo',
        ]);
    }

    public function test_photo_served_only_for_valid_card(): void
    {
        $card = $this->insertCard($this->employeeWithPhoto());
        $this->get('/api/public/id-cards/verify/'.$card->verify_token.'/photo')->assertOk();

        $card->update(['status' => 'revoked', 'revoked_at' => now(), 'revoke_reason' => 'x']);
        $this->getJson('/api/public/id-cards/verify/'.$card->verify_token.'/photo')->assertNotFound();
    }

    public function test_revoked_and_lost_card_is_not_valid(): void
    {
        $revoked = $this->insertCard($this->employeeWithPhoto(), ['status' => 'revoked', 'revoked_at' => now(), 'revoke_reason' => 'x']);
        $lost = $this->insertCard($this->employeeWithPhoto(), ['status' => 'lost', 'revoked_at' => now(), 'revoke_reason' => 'x']);

        $this->getJson('/api/public/id-cards/verify/'.$revoked->verify_token)->assertOk()
            ->assertJsonPath('valid', false)->assertJsonPath('effective_status', 'revoked')->assertJsonPath('photo_url', null);
        $this->getJson('/api/public/id-cards/verify/'.$lost->verify_token)->assertOk()
            ->assertJsonPath('valid', false)->assertJsonPath('effective_status', 'lost');
    }

    public function test_expired_card_is_not_valid(): void
    {
        $card = $this->insertCard($this->employeeWithPhoto(), ['issued_at' => today()->subYears(4), 'expires_at' => today()->subDay()]);

        $this->getJson('/api/public/id-cards/verify/'.$card->verify_token)->assertOk()
            ->assertJsonPath('valid', false)->assertJsonPath('effective_status', 'expired');
    }

    public function test_archived_employee_makes_card_invalid(): void
    {
        $employee = $this->employeeWithPhoto();
        $card = $this->insertCard($employee);
        $employee->delete();

        $this->getJson('/api/public/id-cards/verify/'.$card->verify_token)->assertOk()
            ->assertJsonPath('valid', false)->assertJsonPath('effective_status', 'revoked');
        $this->getJson('/api/public/id-cards/verify/'.$card->verify_token.'/photo')->assertNotFound();
    }

    public function test_unknown_or_malformed_token_is_404_valid_false(): void
    {
        $this->getJson('/api/public/id-cards/verify/'.str_repeat('a', 43))->assertNotFound()->assertExactJson(['valid' => false]);
        $this->getJson('/api/public/id-cards/verify/short')->assertNotFound()->assertExactJson(['valid' => false]);
        $this->getJson('/api/public/id-cards/verify/'.str_repeat('a', 43).'/photo')->assertNotFound();
    }

    public function test_employee_id_is_not_a_valid_token(): void
    {
        $employee = $this->employeeWithPhoto();
        $this->insertCard($employee);

        $this->getJson('/api/public/id-cards/verify/'.$employee->id)->assertNotFound();
    }

    public function test_public_route_has_no_auth_and_is_throttled(): void
    {
        $route = app('router')->getRoutes()->getByName('api.public.id-cards.verify');
        $middleware = $route->gatherMiddleware();

        $this->assertContains('throttle:idcard-verify', $middleware);
        $this->assertEmpty(array_filter($middleware, fn ($m) => is_string($m) && (str_starts_with($m, 'auth') || str_starts_with($m, 'system.access') || $m === 'hr.context')));
    }

    /**
     * BelongsToTenant global scope konsolda o'chiq, shuning uchun oddiy test
     * bypass'ni isbotlay olmaydi. Bu yerda "HTTP kontekst" simulyatsiya qilinadi:
     * runningInConsole=false + boshqa tenant konteksti. Scope chetlab o'tilmasa 404 bo'lardi.
     */
    public function test_verify_bypasses_tenant_scope_in_http_context(): void
    {
        $card = $this->insertCard($this->employeeWithPhoto($this->rootA));

        $prop = new ReflectionProperty($this->app, 'isRunningInConsole');
        $original = $prop->getValue($this->app);
        $context = app(TenantContext::class);

        try {
            $prop->setValue($this->app, false);
            $context->set($this->rootB->id, false);

            // Sanity: scope haqiqatan faol — boshqa tenant uchun karta ko'rinmaydi.
            $this->assertNull(IdCard::query()->where('verify_token', $card->verify_token)->first());
            $this->assertNotNull(IdCard::withoutGlobalScopes()->where('verify_token', $card->verify_token)->first());

            $this->getJson('/api/public/id-cards/verify/'.$card->verify_token)->assertOk()->assertJsonPath('valid', true);
            $this->get('/api/public/id-cards/verify/'.$card->verify_token.'/photo')->assertOk();

            // Tenant'siz (anonim) kontekst — fail-closed whereRaw('1=0') bo'lsa ham ishlashi kerak.
            $context->set(null, false);
            $this->getJson('/api/public/id-cards/verify/'.$card->verify_token)->assertOk()->assertJsonPath('valid', true);
        } finally {
            $prop->setValue($this->app, $original);
            $context->reset();
        }
    }
}
