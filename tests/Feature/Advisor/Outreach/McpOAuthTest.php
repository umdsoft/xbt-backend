<?php

declare(strict_types=1);

namespace Tests\Feature\Advisor\Outreach;

use App\Domains\Advisor\Outreach\Http\Controllers\OAuthController;
use App\Domains\Advisor\Outreach\Models\AuditEntry;
use App\Domains\Advisor\Outreach\Models\McpToken;
use App\Domains\Advisor\Outreach\Services\McpTokenService;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * OAuth 2.1 for claude.ai / Claude Desktop custom connectors: discovery,
 * dynamic registration, consent with platform login, PKCE code exchange,
 * refresh rotation and revocation — end to end over HTTP.
 */
class McpOAuthTest extends OutreachTestCase
{
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private User $viloyat;

    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://app.example.test']);
        $this->viloyat = $this->viloyat();
        $this->verifier = Str::random(64);
        RateLimiter::clear('outreach-oauth-login:127.0.0.1|'.strtolower($this->viloyat->login));
    }

    private function challenge(?string $verifier = null): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier ?? $this->verifier, true)), '+/', '-_'), '=');
    }

    private function registerClient(array $uris = [self::CALLBACK]): string
    {
        return $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => $uris, 'token_endpoint_auth_method' => 'none'])
            ->assertCreated()->json('client_id');
    }

    /** @return array<string, string> */
    private function authParams(string $clientId, array $extra = []): array
    {
        return $extra + [
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::CALLBACK,
            'state' => 'st-123', 'code_challenge' => $this->challenge(), 'code_challenge_method' => 'S256',
        ];
    }

    /** Log in on the consent page and return the authorization code. */
    private function authorize(string $clientId, ?User $user = null): string
    {
        $user ??= $this->viloyat;
        $location = $this->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $user->login, 'password' => 'secret', 'decision' => 'allow'])
            ->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame('st-123', $q['state']);

        return $q['code'];
    }

    private function exchange(string $clientId, string $code, ?string $verifier = null): TestResponse
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK, 'code_verifier' => $verifier ?? $this->verifier,
        ]);
    }

    private function mcp(string $access): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$access, 'Accept' => 'application/json, text/event-stream'])
            ->postJson('/api/mcp/outreach', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    }

    public function test_discovery_metadata_and_www_authenticate_hint(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/api/mcp/outreach')->assertOk()
            ->assertJsonPath('resource', 'https://app.example.test/api/mcp/outreach')
            ->assertJsonPath('authorization_servers.0', 'https://app.example.test');
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('token_endpoint', 'https://app.example.test/oauth/token')
            ->assertJsonPath('code_challenge_methods_supported', ['S256']);

        $header = $this->postJson('/api/mcp/outreach', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized()->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('resource_metadata=', (string) $header);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource/api/mcp/outreach', (string) $header);
    }

    public function test_csrf_protection_is_off_for_machine_endpoints_and_on_for_the_consent_form(): void
    {
        // Unit tests skip CSRF checks, so assert the middleware stack itself
        // (a wrong class name here once made /oauth/register answer 419 in production).
        $router = app('router');
        $stack = fn (string $name): array => $router->gatherRouteMiddleware($router->getRoutes()->getByName($name));
        $forgery = PreventRequestForgery::class;

        $this->assertNotContains($forgery, $stack('outreach.oauth.register'));
        $this->assertNotContains($forgery, $stack('outreach.oauth.token'));
        $this->assertContains($forgery, $stack('outreach.oauth.authorize.submit'));
    }

    public function test_registration_only_accepts_claude_and_loopback_redirects(): void
    {
        $this->registerClient();
        $this->registerClient(['http://localhost:53682/callback']);

        foreach (['https://evil.example/cb', 'http://claude.ai/cb', 'https://claude.ai.evil.example/cb', 'https://claude.ai/cb#frag'] as $bad) {
            $this->postJson('/oauth/register', ['redirect_uris' => [$bad]])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        }
        $this->postJson('/oauth/register', ['redirect_uris' => [self::CALLBACK], 'token_endpoint_auth_method' => 'client_secret_basic'])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
    }

    public function test_bad_client_or_redirect_is_never_redirected(): void
    {
        $clientId = $this->registerClient();

        $this->get('/oauth/authorize?'.http_build_query($this->authParams('mcpc_unknown')))->assertStatus(400)->assertSee('Unknown client');
        $this->get('/oauth/authorize?'.http_build_query($this->authParams($clientId, ['redirect_uri' => 'https://claude.ai/other'])))->assertStatus(400);

        // Trusted client + redirect but no PKCE: the error goes back to the client.
        $location = $this->get('/oauth/authorize?'.http_build_query($this->authParams($clientId, ['code_challenge_method' => 'plain'])))
            ->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('error=invalid_request', $location);
    }

    public function test_consent_page_requires_a_viloyat_login(): void
    {
        $clientId = $this->registerClient();
        $this->get('/oauth/authorize?'.http_build_query($this->authParams($clientId)))->assertOk()->assertSee('Рухсат бериш')
            ->assertSee('<strong>claude.ai</strong>', false);   // the enforced redirect host, not just the self-declared name

        $this->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $this->viloyat->login, 'password' => 'wrong', 'decision' => 'allow'])
            ->assertStatus(401);
        $tuman = $this->tuman();
        $this->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $tuman->login, 'password' => 'secret', 'decision' => 'allow'])
            ->assertStatus(401);

        $deny = $this->post('/oauth/authorize', $this->authParams($clientId) + ['decision' => 'deny'])->headers->get('Location');
        $this->assertStringContainsString('error=access_denied', (string) $deny);
    }

    public function test_full_flow_code_exchange_mcp_call_refresh_and_revoke(): void
    {
        $clientId = $this->registerClient();
        $code = $this->authorize($clientId);

        $this->exchange($clientId, $code, Str::random(64))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $tokens = $this->exchange($clientId, $code)->assertOk()->assertJsonPath('token_type', 'Bearer')->json();
        $this->exchange($clientId, $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');  // single use

        $this->mcp($tokens['access_token'])->assertOk()->assertJsonStructure(['result' => ['tools']]);
        $row = McpToken::query()->where('oauth_client_id', $clientId)->firstOrFail();
        $this->assertSame($this->viloyat->id, $row->user_id);
        $this->assertTrue(AuditEntry::query()->where('action', 'oauth.authorized')->where('entity_id', $clientId)->exists());

        $new = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId])
            ->assertOk()->json();
        $this->assertNotSame($tokens['access_token'], $new['access_token']);
        $this->mcp($tokens['access_token'])->assertUnauthorized();                 // old access dead
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId])
            ->assertStatus(400);                                                   // old refresh dead
        $this->mcp($new['access_token'])->assertOk();
        $this->assertSame(1, McpToken::query()->where('oauth_client_id', $clientId)->count(), 'one row per connection');

        // Revoked on the "MCP токен" page: both tokens stop working.
        app(McpTokenService::class)->revoke(Actor::ui($this->viloyat), $row->id);
        $this->mcp($new['access_token'])->assertUnauthorized();
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $new['refresh_token'], 'client_id' => $clientId])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_code_is_bound_to_client_and_redirect_and_expires(): void
    {
        $clientId = $this->registerClient();
        $other = $this->registerClient();

        $this->exchange($other, $this->authorize($clientId))->assertStatus(400);

        $code = $this->authorize($clientId);
        $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId,
            'redirect_uri' => 'https://claude.ai/other', 'code_verifier' => $this->verifier])->assertStatus(400);

        $code = $this->authorize($clientId);
        $this->travel(6)->minutes();
        $this->exchange($clientId, $code)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_access_is_refused_when_the_user_loses_mcp_rights(): void
    {
        $clientId = $this->registerClient();
        $tokens = $this->exchange($clientId, $this->authorize($clientId))->json();

        DB::connection('auth')->table('users')->where('id', $this->viloyat->id)->update(['is_active' => false]);

        $this->mcp($tokens['access_token'])->assertUnauthorized();
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId])
            ->assertStatus(400);
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        $clientId = $this->registerClient();
        foreach (range(1, 5) as $_) {
            $this->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $this->viloyat->login, 'password' => 'nope', 'decision' => 'allow']);
        }

        $this->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $this->viloyat->login, 'password' => 'secret', 'decision' => 'allow'])
            ->assertStatus(429);
    }

    public function test_login_is_case_sensitive_like_the_platform_login(): void
    {
        $clientId = $this->registerClient();
        $upper = mb_strtoupper($this->viloyat->login);
        $this->assertNotSame($this->viloyat->login, $upper);

        $this->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $upper, 'password' => 'secret', 'decision' => 'allow'])
            ->assertStatus(401);
    }

    public function test_forged_forwarded_for_does_not_reset_the_login_lockout(): void
    {
        $clientId = $this->registerClient();
        foreach (range(1, 5) as $i) {
            $this->withHeader('X-Forwarded-For', "203.0.113.{$i}")
                ->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $this->viloyat->login, 'password' => 'nope', 'decision' => 'allow'])
                ->assertStatus(401);
        }

        $this->withHeader('X-Forwarded-For', '203.0.113.99')
            ->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $this->viloyat->login, 'password' => 'secret', 'decision' => 'allow'])
            ->assertStatus(429);
    }

    public function test_one_login_is_locked_after_many_failures_from_different_addresses(): void
    {
        $clientId = $this->registerClient();
        foreach (range(1, 20) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])
                ->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $this->viloyat->login, 'password' => 'nope', 'decision' => 'allow'])
                ->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200'])
            ->post('/oauth/authorize', $this->authParams($clientId) + ['login' => $this->viloyat->login, 'password' => 'secret', 'decision' => 'allow'])
            ->assertStatus(429);
    }

    public function test_client_registration_has_a_global_hourly_cap(): void
    {
        RateLimiter::increment(OAuthController::REGISTER_LIMIT_KEY, 3600, OAuthController::REGISTRATIONS_PER_HOUR);

        $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::CALLBACK]])
            ->assertStatus(429)->assertJsonPath('error', 'temporarily_unavailable');
    }
}
