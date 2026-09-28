<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\OAuth;

use App\Domains\Advisor\Outreach\Models\McpToken;
use App\Domains\Advisor\Outreach\Models\OAuthClient;
use App\Domains\Advisor\Outreach\Models\OAuthCode;
use App\Domains\Advisor\Outreach\Services\AuditLogger;
use App\Domains\Advisor\Outreach\Services\McpTokenService;
use App\Domains\Advisor\Outreach\Services\OutreachGate;
use App\Domains\Advisor\Outreach\Support\Actor;
use App\Domains\Advisor\Support\AdvisorAccess;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Minimal OAuth 2.1 authorization server for the outreach MCP endpoint, so
 * claude.ai / Claude Desktop can add it as a custom connector.
 *
 * - Clients register themselves (RFC 7591); public clients only, PKCE S256 only.
 * - redirect_uris are limited to claude.ai / claude.com (+ loopback for CLI tools).
 * - Only a viloyat advisor with `outreach.mcp` can authorize; the resulting
 *   connection is an ordinary outreach MCP token (same checks, audit, limits,
 *   and revocable on the "MCP токен" page), with a rotating refresh token.
 * - Codes, access and refresh tokens are stored as sha256 only.
 */
final class OAuthServer
{
    public const SCOPE = 'mcp:outreach';

    private const CLIENT_PREFIX = 'mcpc_';

    public function __construct(
        private readonly McpTokenService $tokens,
        private readonly AdvisorAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    public static function issuer(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function resource(): string
    {
        return self::issuer().'/api/'.trim((string) config('outreach.mcp.path'), '/');
    }

    /** @return array<string, mixed> RFC 9728 */
    public function protectedResourceMetadata(): array
    {
        return [
            'resource' => self::resource(),
            'authorization_servers' => [self::issuer()],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Xorazm Outreach CRM',
        ];
    }

    /** @return array<string, mixed> RFC 8414 */
    public function authorizationServerMetadata(): array
    {
        $base = self::issuer();

        return [
            'issuer' => $base,
            'authorization_endpoint' => $base.'/oauth/authorize',
            'token_endpoint' => $base.'/oauth/token',
            'registration_endpoint' => $base.'/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => [self::SCOPE],
        ];
    }

    /**
     * RFC 7591 dynamic client registration.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function register(array $meta): array
    {
        $uris = $meta['redirect_uris'] ?? null;
        if (! is_array($uris) || $uris === [] || count($uris) > 5) {
            throw new OAuthError('invalid_redirect_uri', 'redirect_uris: 1-5 URIs required.');
        }
        foreach ($uris as $uri) {
            if (! is_string($uri) || ! $this->redirectAllowed($uri)) {
                throw new OAuthError('invalid_redirect_uri', 'redirect_uri not allowed: '.(is_string($uri) ? $uri : '?'));
            }
        }
        $method = $meta['token_endpoint_auth_method'] ?? 'none';
        if ($method !== 'none') {
            throw new OAuthError('invalid_client_metadata', 'Only public clients (token_endpoint_auth_method=none) are supported.');
        }
        foreach ((array) ($meta['grant_types'] ?? ['authorization_code']) as $g) {
            if (! in_array($g, ['authorization_code', 'refresh_token'], true)) {
                throw new OAuthError('invalid_client_metadata', "Unsupported grant_type: {$g}");
            }
        }

        $client = OAuthClient::query()->create([
            'client_id' => self::CLIENT_PREFIX.Str::random(32),
            'client_name' => mb_substr((string) ($meta['client_name'] ?? 'MCP client'), 0, 200),
            'redirect_uris' => array_values($uris),
        ]);
        $this->audit->log(Actor::system(), 'oauth.client_registered', 'oauth_client', $client->client_id, [
            'client_name' => $client->client_name, 'redirect_uris' => $client->redirect_uris,
        ]);

        return [
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at?->getTimestamp(),
            'client_name' => $client->client_name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ];
    }

    /**
     * Validate an /oauth/authorize request.
     *
     * @param  array<string, mixed>  $q
     * @return array{client: OAuthClient, redirect_uri: string, state: ?string, code_challenge: string, scope: string}
     */
    public function validateAuthorize(array $q): array
    {
        $client = OAuthClient::query()->where('client_id', (string) ($q['client_id'] ?? ''))->whereNull('revoked_at')->first();
        if ($client === null) {
            throw new OAuthError('invalid_client', 'Unknown client.');
        }
        $redirect = (string) ($q['redirect_uri'] ?? '');
        if (! $client->allowsRedirect($redirect)) {
            throw new OAuthError('invalid_request', 'redirect_uri does not match the registered ones.');
        }

        // From here on the client and redirect are trusted: errors go back to the client.
        if (($q['response_type'] ?? '') !== 'code') {
            throw new OAuthError('unsupported_response_type', 'response_type must be code.', true);
        }
        $challenge = (string) ($q['code_challenge'] ?? '');
        if (($q['code_challenge_method'] ?? '') !== 'S256' || ! preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) {
            throw new OAuthError('invalid_request', 'PKCE with code_challenge_method=S256 is required.', true);
        }
        if (isset($q['resource']) && rtrim((string) $q['resource'], '/') !== self::resource()) {
            throw new OAuthError('invalid_target', 'Unknown resource.', true);
        }

        return [
            'client' => $client,
            'redirect_uri' => $redirect,
            'state' => isset($q['state']) ? (string) $q['state'] : null,
            'code_challenge' => $challenge,
            'scope' => self::SCOPE,
        ];
    }

    /** Only a viloyat advisor who may use MCP can grant access. */
    public function mayAuthorize(User $user): bool
    {
        return (bool) $user->is_active && $this->access->can($user, OutreachGate::MCP);
    }

    /**
     * The person approved: issue a one-time code and return the redirect URL.
     *
     * @param  array{client: OAuthClient, redirect_uri: string, state: ?string, code_challenge: string, scope: string}  $req
     */
    public function approve(User $user, array $req, ?string $ip): string
    {
        $code = Str::random(48);
        OAuthCode::query()->create([
            'code_hash' => hash('sha256', $code),
            'client_id' => $req['client']->client_id,
            'user_id' => $user->id,
            'redirect_uri' => $req['redirect_uri'],
            'code_challenge' => $req['code_challenge'],
            'scope' => $req['scope'],
            'expires_at' => now()->addSeconds((int) config('outreach.mcp.oauth.code_ttl_seconds', 300)),
        ]);
        $this->audit->log(Actor::ui($user, $ip), 'oauth.authorized', 'oauth_client', $req['client']->client_id, [
            'client_name' => $req['client']->client_name,
        ]);

        return $this->redirectWith($req['redirect_uri'], ['code' => $code, 'state' => $req['state']]);
    }

    /** @param  array<string, string|null>  $params */
    public function redirectWith(string $uri, array $params): string
    {
        $query = http_build_query(array_filter($params, fn ($v) => $v !== null));

        return $uri.(str_contains($uri, '?') ? '&' : '?').$query;
    }

    /**
     * POST /oauth/token.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    public function token(array $p, ?string $ip): array
    {
        return match ($p['grant_type'] ?? null) {
            'authorization_code' => $this->exchangeCode($p, $ip),
            'refresh_token' => $this->refresh($p, $ip),
            default => throw new OAuthError('unsupported_grant_type', 'grant_type must be authorization_code or refresh_token.'),
        };
    }

    /** @param  array<string, mixed>  $p
     * @return array<string, mixed> */
    private function exchangeCode(array $p, ?string $ip): array
    {
        $clientId = (string) ($p['client_id'] ?? '');
        $verifier = (string) ($p['code_verifier'] ?? '');
        if (! preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) {
            throw new OAuthError('invalid_request', 'code_verifier is required (43-128 chars).');
        }

        return DB::connection('advisor')->transaction(function () use ($p, $clientId, $verifier, $ip): array {
            $code = OAuthCode::query()->where('code_hash', hash('sha256', (string) ($p['code'] ?? '')))->lockForUpdate()->first();

            $valid = $code !== null
                && $code->used_at === null
                && $code->expires_at->isFuture()
                && hash_equals($code->client_id, $clientId)
                && hash_equals($code->redirect_uri, (string) ($p['redirect_uri'] ?? ''))
                && hash_equals($code->code_challenge, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
            if (! $valid) {
                throw new OAuthError('invalid_grant', 'The authorization code is invalid, expired or already used.');
            }
            $code->forceFill(['used_at' => now()])->save();

            $client = OAuthClient::query()->where('client_id', $clientId)->whereNull('revoked_at')->first();
            $user = User::query()->find($code->user_id);
            if ($client === null || $user === null || ! $this->mayAuthorize($user)) {
                throw new OAuthError('invalid_grant', 'The grant is no longer valid.');
            }
            $client->forceFill(['last_used_at' => now()])->save();

            $issued = $this->tokens->issueOAuth($user, $client, $ip);

            return $this->tokenResponse($issued['access'], $issued['refresh']);
        });
    }

    /** @param  array<string, mixed>  $p
     * @return array<string, mixed> */
    private function refresh(array $p, ?string $ip): array
    {
        return DB::connection('advisor')->transaction(function () use ($p, $ip): array {
            $row = McpToken::query()->where('refresh_hash', hash('sha256', (string) ($p['refresh_token'] ?? '')))->lockForUpdate()->first();

            $valid = $row !== null
                && $row->revoked_at === null
                && $row->refresh_expires_at?->isFuture()
                && hash_equals((string) $row->oauth_client_id, (string) ($p['client_id'] ?? ''));
            $user = $valid ? User::query()->find($row->user_id) : null;
            if (! $valid || $user === null || ! $this->mayAuthorize($user)) {
                throw new OAuthError('invalid_grant', 'The refresh token is invalid, expired or revoked.');
            }

            $rotated = $this->tokens->rotateOAuth($row, $user, $ip);

            return $this->tokenResponse($rotated['access'], $rotated['refresh']);
        });
    }

    /** @return array<string, mixed> */
    private function tokenResponse(string $access, string $refresh): array
    {
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => (int) config('outreach.mcp.oauth.access_ttl_minutes', 60) * 60,
            'refresh_token' => $refresh,
            'scope' => self::SCOPE,
        ];
    }

    private function redirectAllowed(string $uri): bool
    {
        $parts = parse_url($uri);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['fragment'])) {
            return false;
        }
        $host = strtolower($parts['host']);

        if ($parts['scheme'] === 'https') {
            foreach ((array) config('outreach.mcp.oauth.redirect_hosts', ['claude.ai', 'claude.com']) as $allowed) {
                if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                    return true;
                }
            }

            return false;
        }

        // Native/CLI clients (e.g. Claude Code) receive the code on a loopback port.
        return $parts['scheme'] === 'http' && in_array($host, ['localhost', '127.0.0.1'], true)
            && (bool) config('outreach.mcp.oauth.allow_loopback', true);
    }
}
