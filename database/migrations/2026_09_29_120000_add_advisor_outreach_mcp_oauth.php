<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADVISOR — OUTREACH: OAuth 2.1 for the MCP endpoint so it can be added as a
 * claude.ai / Claude Desktop custom connector (owner decision 2026-09-28).
 *
 *   outreach_oauth_clients  dynamically registered clients (RFC 7591), public, PKCE only
 *   outreach_oauth_codes    one-time authorization codes (hash only, short-lived)
 *   outreach_mcp_tokens     + OAuth link and rotating refresh token (hash only)
 *
 * An OAuth connection is one row in outreach_mcp_tokens, so it shows up and can
 * be revoked on the existing "MCP токен" page. Forward-only, idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $schema = Schema::connection('advisor');

        if (! $schema->hasTable('outreach_oauth_clients')) {
            $schema->create('outreach_oauth_clients', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('client_id', 64)->unique();
                $t->string('client_name', 200)->nullable();
                $t->jsonb('redirect_uris');
                $t->timestampTz('last_used_at')->nullable();
                $t->timestampTz('revoked_at')->nullable();
                $t->timestamps();
            });
        }

        if (! $schema->hasTable('outreach_oauth_codes')) {
            $schema->create('outreach_oauth_codes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->char('code_hash', 64)->unique();
                $t->string('client_id', 64)->index();
                $t->uuid('user_id');
                $t->text('redirect_uri');
                $t->string('code_challenge', 128);
                $t->string('scope', 100)->nullable();
                $t->timestampTz('expires_at');
                $t->timestampTz('used_at')->nullable();
                $t->timestampTz('created_at')->useCurrent();
            });
        }

        $schema->table('outreach_mcp_tokens', function (Blueprint $t) use ($schema) {
            if (! $schema->hasColumn('outreach_mcp_tokens', 'oauth_client_id')) {
                $t->string('oauth_client_id', 64)->nullable()->index();
            }
            if (! $schema->hasColumn('outreach_mcp_tokens', 'refresh_hash')) {
                $t->char('refresh_hash', 64)->nullable()->unique();
            }
            if (! $schema->hasColumn('outreach_mcp_tokens', 'refresh_expires_at')) {
                $t->timestampTz('refresh_expires_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $schema = Schema::connection('advisor');
        $schema->dropIfExists('outreach_oauth_codes');
        $schema->dropIfExists('outreach_oauth_clients');
        $schema->table('outreach_mcp_tokens', function (Blueprint $t) {
            $t->dropColumn(['oauth_client_id', 'refresh_hash', 'refresh_expires_at']);
        });
    }
};
