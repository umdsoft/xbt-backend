<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\It\Http\Controllers\LeadController;
use App\Domains\It\Jobs\ForwardLeadToCrm;
use App\Domains\It\Models\Lead;
use App\Domains\It\Support\IpHasher;
use App\Domains\It\Support\Iso3166;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * `POST /api/it/leads` (API-CONTRACT.md "Write"): validation, honeypot,
 * Turnstile, rate limits, IP hashing, storage, CRM dispatch flag.
 */
final class LeadApiTest extends ItTestCase
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    private bool $turnstileSuccess = true;

    /** @var array<string, string> Extra siteverify fields (action, hostname). */
    private array $turnstileExtra = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([self::VERIFY_URL => fn () => Http::response([
            'success' => $this->turnstileSuccess,
            'error-codes' => $this->turnstileSuccess ? [] : ['invalid-input-response'],
            ...$this->turnstileExtra,
        ])]);
    }

    private function turnstile(bool $success): void
    {
        $this->turnstileSuccess = $success;
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'company' => 'Acme GmbH',
            'country' => 'de',
            'sector' => 'software',
            'team_size' => '51-200',
            'interest' => 'open_center',
            'name' => 'Jane Doe',
            'email' => 'Jane.'.Str::lower(Str::random(8)).'@Acme-Example.test',
            'phone' => '+49 30 1234567',
            'call_request' => ['date' => now()->addDays(3)->format('Y-m-d'), 'time_from' => '10:00', 'time_to' => '11:00', 'timezone' => 'Europe/Berlin'],
            'message' => 'We want to open a delivery centre.',
            'locale' => 'en',
            'consent' => true,
            'turnstile_token' => 'XXXX.DUMMY.TOKEN.XXXX',
            'website' => '',
        ], $overrides);
    }

    private function submit(array $payload, string $ip = '203.0.113.10'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/it/leads', $payload);
    }

    public function test_valid_lead_is_stored_with_hashed_ip(): void
    {
        $payload = $this->payload();

        $response = $this->submit($payload, '198.51.100.7')->assertCreated();

        $id = $response->json('id');
        $this->assertTrue(Str::isUuid($id));
        $this->assertSame(LeadController::THANK_YOU['en'], $response->json('message'));

        $lead = Lead::query()->findOrFail($id);
        $this->assertSame('DE', $lead->country);
        $this->assertSame(strtolower($payload['email']), $lead->email);
        $this->assertSame(Lead::STATUS_NEW, $lead->status);
        $this->assertSame('Europe/Berlin', $lead->call_request['timezone']);
        $this->assertNotNull($lead->consent_at);
        $this->assertSame(IpHasher::hash('198.51.100.7'), $lead->ip_hash);
        $this->assertSame(64, strlen($lead->ip_hash));
        $this->assertStringNotContainsString('198.51.100.7', json_encode($lead->getAttributes()));

        Http::assertSent(fn (HttpRequest $r): bool => $r->url() === self::VERIFY_URL
            && $r['secret'] === config('it.turnstile.secret')
            && $r['response'] === 'XXXX.DUMMY.TOKEN.XXXX');
    }

    public function test_default_test_secret_in_testing(): void
    {
        $this->assertSame('1x0000000000000000000000000000000AA', config('it.turnstile.secret'));
    }

    public function test_thank_you_is_localized(): void
    {
        $this->submit($this->payload(['locale' => 'uz']))->assertCreated()
            ->assertJsonPath('message', LeadController::THANK_YOU['uz']);
        $this->submit($this->payload(['locale' => 'ru']), '203.0.113.11')->assertCreated()
            ->assertJsonPath('message', LeadController::THANK_YOU['ru']);
    }

    public function test_validation_errors(): void
    {
        $this->submit([])->assertStatus(422)->assertJsonValidationErrors([
            'company', 'country', 'sector', 'team_size', 'interest', 'name', 'email', 'consent', 'turnstile_token',
        ]);

        $this->submit($this->payload([
            'country' => 'XX', 'sector' => 'mining', 'team_size' => '5', 'interest' => 'x',
            'email' => 'not-an-email', 'consent' => false, 'company' => str_repeat('a', 161),
            'message' => str_repeat('m', 3001), 'locale' => 'de',
        ]), '203.0.113.12')->assertStatus(422)->assertJsonValidationErrors([
            'country', 'sector', 'team_size', 'interest', 'email', 'consent', 'company', 'message', 'locale',
        ]);

        $this->submit($this->payload([
            'call_request' => ['date' => '2020-01-01', 'time_from' => '12:00', 'time_to' => '11:00', 'timezone' => 'Mars/Base'],
        ]), '203.0.113.13')->assertStatus(422)->assertJsonValidationErrors([
            'call_request.date', 'call_request.time_to', 'call_request.timezone',
        ]);

        $this->assertSame(0, Lead::query()->where('company', 'Acme GmbH')->where('created_at', '>=', now()->subMinute())->count());
    }

    public function test_optional_fields_may_be_null(): void
    {
        $this->submit($this->payload(['phone' => null, 'call_request' => null, 'message' => null]))->assertCreated();
    }

    public function test_honeypot_drops_request_silently(): void
    {
        $email = 'bot.'.Str::lower(Str::random(8)).'@spam.test';

        $response = $this->submit($this->payload(['website' => 'http://spam.example', 'email' => $email]))->assertCreated();

        $this->assertTrue(Str::isUuid($response->json('id')));
        $this->assertFalse(Lead::query()->where('email', $email)->exists());
        Http::assertNothingSent();
    }

    public function test_turnstile_failure_rejects_lead(): void
    {
        $this->turnstile(false);
        $email = 'fail.'.Str::lower(Str::random(8)).'@acme.test';

        $this->submit($this->payload(['email' => $email]))->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);

        $this->assertFalse(Lead::query()->where('email', $email)->exists());
    }

    public function test_missing_turnstile_secret_fails_closed(): void
    {
        config(['it.turnstile.secret' => null]);
        $email = 'nosecret.'.Str::lower(Str::random(8)).'@acme.test';

        $this->submit($this->payload(['email' => $email]))->assertStatus(422);

        $this->assertFalse(Lead::query()->where('email', $email)->exists());
        Http::assertNothingSent();
    }

    public function test_turnstile_token_for_another_action_is_rejected(): void
    {
        $this->turnstileExtra = ['action' => 'newsletter', 'hostname' => 'it.digital-xorazm.uz'];

        $this->submit($this->payload())->assertStatus(422)->assertJsonValidationErrors(['turnstile_token']);
    }

    public function test_turnstile_hostname_must_match_when_configured(): void
    {
        config(['it.turnstile.hostnames' => ['it.digital-xorazm.uz']]);

        $this->turnstileExtra = ['action' => 'lead', 'hostname' => 'evil.example'];
        $this->submit($this->payload(), '192.0.2.90')->assertStatus(422);

        $this->turnstileExtra = ['action' => 'lead', 'hostname' => 'IT.digital-xorazm.uz'];
        $this->submit($this->payload(), '192.0.2.91')->assertCreated();
    }

    public function test_production_requires_action_and_configured_hostnames(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        $this->turnstileExtra = ['hostname' => 'it.digital-xorazm.uz'];

        config(['it.turnstile.hostnames' => ['it.digital-xorazm.uz']]);
        $this->submit($this->payload(), '192.0.2.92')->assertStatus(422); // no action in the answer

        $this->turnstileExtra = ['action' => 'lead', 'hostname' => 'it.digital-xorazm.uz'];
        config(['it.turnstile.hostnames' => []]);
        $this->submit($this->payload(), '192.0.2.93')->assertStatus(422); // hostnames not configured

        config(['it.turnstile.hostnames' => ['it.digital-xorazm.uz']]);
        $this->submit($this->payload(), '192.0.2.94')->assertCreated();
    }

    public function test_spoofed_x_forwarded_for_does_not_bypass_the_ip_limit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->withHeader('X-Forwarded-For', "198.18.0.{$i}")
                ->submit($this->payload(), '192.0.2.60')->assertCreated();
        }

        $this->withHeader('X-Forwarded-For', '198.18.0.99')
            ->submit($this->payload(), '192.0.2.60')->assertStatus(429);
    }

    public function test_rate_limit_five_per_minute_per_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->submit($this->payload(), '192.0.2.50')->assertCreated();
        }

        $this->submit($this->payload(), '192.0.2.50')->assertStatus(429)->assertHeader('Retry-After');
        $this->submit($this->payload(), '192.0.2.51')->assertCreated();
    }

    public function test_rate_limit_twenty_per_day_per_ip(): void
    {
        for ($batch = 0; $batch < 4; $batch++) {
            for ($i = 0; $i < 5; $i++) {
                $this->submit($this->payload(), '192.0.2.60')->assertCreated();
            }
            $this->travel(2)->minutes();
        }

        $this->submit($this->payload(), '192.0.2.60')->assertStatus(429);
    }

    public function test_rate_limit_three_per_day_per_email(): void
    {
        $email = 'same.'.Str::lower(Str::random(8)).'@acme.test';

        foreach (['192.0.2.70', '192.0.2.71', '192.0.2.72'] as $ip) {
            $this->submit($this->payload(['email' => $email]), $ip)->assertCreated();
        }

        $this->submit($this->payload(['email' => strtoupper($email)]), '192.0.2.73')->assertStatus(429);
        $this->assertSame(3, Lead::query()->where('email', $email)->count());
    }

    public function test_crm_job_dispatched_only_when_flag_is_on(): void
    {
        Queue::fake();

        config(['it.crm.forward_leads' => false]);
        $this->submit($this->payload(), '203.0.113.20')->assertCreated();
        Queue::assertNotPushed(ForwardLeadToCrm::class);

        config(['it.crm.forward_leads' => true]);
        $id = $this->submit($this->payload(), '203.0.113.21')->assertCreated()->json('id');
        Queue::assertPushed(ForwardLeadToCrm::class, fn (ForwardLeadToCrm $job): bool => $job->leadId === $id);
    }

    public function test_lead_endpoint_is_stateless(): void
    {
        $response = $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/'])
            ->post('/api/it/leads', $this->payload(), ['Accept' => 'application/json']);

        $response->assertCreated();
        $this->assertEmpty($response->headers->getCookies(), 'no session, no CSRF cookie');
    }

    public function test_iso_country_list_is_complete(): void
    {
        $this->assertCount(249, array_unique(Iso3166::codes()));
        $this->assertTrue(Iso3166::isValid('uz'));
        $this->assertFalse(Iso3166::isValid('XA'));
    }
}
