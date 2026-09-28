<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * IT INVESTMENT PORTAL (it.digital-xorazm.uz) — `it` schema.
 *
 * CMS content (pages/sections/facts/catalogues/media), incoming web leads,
 * settings, an append-only audit log and per-admin MFA secrets.
 *
 * Conventions (yoshlar/outreach pattern):
 *   - PostgreSQL only; the schema is created BEFORE the tables (otherwise
 *     they would land in `public`).
 *   - Forward-only and idempotent: an existing table is left untouched.
 *   - Translatable fields are jsonb `{en, ru, uz}`.
 *   - Columns pointing at auth.users / advisor.* are plain uuid (no cross-schema FK).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        DB::connection('it')->statement('CREATE SCHEMA IF NOT EXISTS it');
        $schema = Schema::connection('it');

        // ---------- Media (referenced by catalogues) ----------

        // disk `it_public` = CMS upload (path relative to the disk root);
        // disk `static`    = seed image served by the frontend (/img/{path}-{w}.{ext}).
        $this->create($schema, 'media_assets', function (Blueprint $t) {
            $t->id();
            $t->string('key', 120)->nullable()->unique();     // image key from content/images.yaml
            $t->string('disk', 20);
            $t->string('path', 500);
            $t->integer('width')->nullable();
            $t->integer('height')->nullable();
            $t->string('mime', 100)->nullable();
            $t->integer('size_bytes')->nullable();
            $t->jsonb('alt')->nullable();
            $t->string('author', 300);
            $t->string('license', 120);
            $t->string('license_url', 500)->nullable();       // required unless license = client (model rule)
            $t->string('source_url', 500)->nullable();        // required unless license = client (model rule)
            $t->string('commons_title', 500)->nullable();
            $t->string('place', 500)->nullable();
            $t->jsonb('focal')->nullable();
            $t->string('status', 12)->default('published')->index();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        // ---------- Pages ----------

        $this->create($schema, 'pages', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 80)->unique();
            $t->jsonb('title');
            $t->jsonb('seo_title')->nullable();
            $t->jsonb('seo_description')->nullable();
            $t->string('og_image_key', 120)->nullable();
            $t->string('status', 12)->default('draft')->index();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        $this->create($schema, 'sections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('page_id')->constrained('pages')->cascadeOnDelete();
            $t->string('key', 80);
            $t->string('type', 40);
            $t->integer('sort')->default(0);
            $t->jsonb('eyebrow')->nullable();
            $t->jsonb('title')->nullable();
            $t->jsonb('body')->nullable();
            $t->jsonb('data')->nullable();                     // type-specific, stored as-is
            $t->string('status', 12)->default('draft');
            $t->timestamps();

            $t->unique(['page_id', 'key']);
            $t->index(['page_id', 'sort']);
        });

        // ---------- Facts registry ----------

        $this->create($schema, 'facts', function (Blueprint $t) {
            $t->string('id', 120)->primary();                  // fact id from content/facts.yaml
            $t->jsonb('value');
            $t->decimal('number', 24, 6)->nullable();          // parsed from value.en
            $t->string('prefix', 40)->default('');
            $t->string('suffix', 40)->default('');
            $t->jsonb('label')->nullable();
            $t->text('quote')->nullable();
            $t->text('source')->nullable();
            $t->text('source_title')->nullable();
            $t->string('source_url', 1000)->nullable();
            $t->string('valid_as_of', 300)->nullable();
            $t->string('scope', 40)->nullable()->index();
            $t->string('category', 60)->nullable()->index();
            $t->string('region', 120)->nullable();
            $t->text('notes')->nullable();
            $t->string('status', 12)->default('unverified')->index();
            $t->integer('sort')->default(0);
            $t->timestampTz('verified_at')->nullable();        // set when flipped to published in the CMS
            $t->uuid('verified_by')->nullable();               // auth.users.id
            $t->timestamps();
        });

        // ---------- Catalogues ----------

        $this->create($schema, 'residents', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 160)->unique();
            $t->string('name', 200);
            $t->string('legal_name', 200)->nullable();
            $t->string('it_park_resident_id', 60)->nullable();
            $t->string('sector', 80)->nullable()->index();
            $t->string('sub_sector', 80)->nullable();
            $t->integer('employees_count')->nullable();
            $t->string('size_bucket', 10)->nullable()->index(); // derived from employees_count
            $t->jsonb('export_markets')->nullable();           // ["KZ","RU"]
            $t->jsonb('description')->nullable();
            $t->string('website', 300)->nullable();
            $t->string('district', 120)->nullable();
            $t->string('resident_since', 7)->nullable();       // YYYY or YYYY-MM
            $t->foreignId('logo_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->string('contact_email', 254)->nullable();      // internal, never public
            $t->boolean('publish_consent')->default(false);
            $t->string('status', 12)->default('draft')->index();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        $this->create($schema, 'partners', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 160)->unique();
            $t->jsonb('name');
            $t->string('type', 40)->nullable()->index();
            $t->char('country', 2)->nullable();
            $t->jsonb('description')->nullable();
            $t->string('website', 300)->nullable();
            $t->string('contact_person_public', 200)->nullable();
            $t->foreignId('logo_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->boolean('publish_consent')->default(false);
            $t->string('status', 12)->default('draft')->index();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        $this->create($schema, 'education_centers', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 160)->unique();
            $t->jsonb('name');
            $t->string('type', 40)->nullable()->index();
            $t->string('district', 120)->nullable();
            $t->jsonb('programs')->nullable();                 // ["Software engineering", ...]
            $t->jsonb('languages')->nullable();                // ["uz","ru","en"]
            $t->integer('graduates_per_year')->nullable();
            $t->smallInteger('graduates_year')->nullable();
            $t->text('graduates_source')->nullable();
            $t->string('website', 300)->nullable();
            $t->foreignId('logo_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->boolean('publish_consent')->default(false);
            $t->string('status', 12)->default('draft')->index();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        $this->create($schema, 'startups', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 160)->unique();
            $t->string('name', 200);
            $t->string('stage', 20)->nullable()->index();
            $t->string('sector', 80)->nullable()->index();
            $t->integer('team_size')->nullable();
            $t->smallInteger('founded_year')->nullable();
            $t->jsonb('looking_for')->nullable();              // ["investment","partner"]
            $t->jsonb('description')->nullable();
            $t->string('website', 300)->nullable();
            $t->string('contact_email', 254)->nullable();      // internal, never public
            $t->foreignId('logo_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->boolean('publish_consent')->default(false);
            $t->string('status', 12)->default('draft')->index();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        $this->create($schema, 'companies', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 160)->unique();
            $t->string('name', 200);
            $t->string('sector', 80)->nullable()->index();
            $t->integer('employees_count')->nullable();
            $t->jsonb('description')->nullable();
            $t->string('website', 300)->nullable();
            $t->foreignId('logo_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->boolean('publish_consent')->default(false);
            $t->string('status', 12)->default('draft')->index();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        $this->create($schema, 'projects', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 160)->unique();
            $t->jsonb('title');
            $t->string('sector', 80)->nullable()->index();
            $t->bigInteger('investment_required_usd')->nullable();
            $t->string('stage', 20)->nullable()->index();
            $t->string('location', 200)->nullable();
            $t->string('land_or_building', 300)->nullable();
            $t->jsonb('description')->nullable();
            $t->string('contact', 300)->nullable();            // internal, never public
            $t->text('source_document')->nullable();
            $t->boolean('publish_consent')->default(false);
            $t->string('status', 12)->default('draft')->index();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        $this->create($schema, 'events', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 160)->unique();
            $t->jsonb('title');
            $t->string('type', 30)->nullable()->index();
            $t->timestampTz('starts_at')->index();
            $t->timestampTz('ends_at')->nullable();
            $t->string('city', 120)->nullable();
            $t->string('format', 10)->nullable();
            $t->jsonb('description')->nullable();
            $t->string('registration_url', 500)->nullable();
            $t->foreignId('cover_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->jsonb('gallery')->nullable();                  // [media_asset id, ...]
            $t->string('status', 12)->default('draft')->index();
            $t->integer('sort')->default(0);
            $t->timestamps();
        });

        $this->create($schema, 'news_posts', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 160)->unique();
            $t->jsonb('title');
            $t->jsonb('excerpt')->nullable();
            $t->jsonb('body')->nullable();
            $t->timestampTz('published_at')->nullable()->index();
            $t->foreignId('cover_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $t->string('status', 12)->default('draft')->index();
            $t->timestamps();
        });

        $this->create($schema, 'faqs', function (Blueprint $t) {
            $t->id();
            $t->string('key', 120)->unique();
            $t->string('category', 60)->nullable()->index();
            $t->jsonb('question');
            $t->jsonb('answer');
            $t->integer('sort')->default(0);
            $t->string('status', 12)->default('draft')->index();
            $t->timestamps();
        });

        // ---------- Incoming requests (contact form) ----------

        $this->create($schema, 'leads', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('company', 160);
            $t->char('country', 2);
            $t->string('sector', 20);
            $t->string('team_size', 10);
            $t->string('interest', 20);
            $t->string('name', 120);
            $t->string('email', 254)->index();
            $t->string('phone', 40)->nullable();
            $t->jsonb('call_request')->nullable();
            $t->text('message')->nullable();
            $t->string('locale', 2);
            $t->timestampTz('consent_at');
            $t->char('ip_hash', 64)->index();                  // HMAC-SHA256(ip, app key); raw IP never stored
            // new -> contacted -> qualified -> closed | spam
            $t->string('status', 12)->default('new')->index();
            $t->text('notes')->nullable();
            // Outreach CRM forwarding (idempotency + diagnostics).
            $t->timestampTz('crm_forwarded_at')->nullable();
            $t->uuid('crm_company_id')->nullable();
            $t->uuid('crm_contact_id')->nullable();
            $t->uuid('crm_touch_id')->nullable();
            $t->smallInteger('crm_attempts')->default(0);
            $t->text('crm_last_error')->nullable();
            $t->timestamps();

            $t->index('created_at');
        });

        // ---------- Settings / audit / admin security ----------

        $this->create($schema, 'settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->jsonb('value')->nullable();
            $t->timestamps();
        });

        $this->create($schema, 'audit_log', function (Blueprint $t) {
            $t->id();
            $t->uuid('user_id')->nullable()->index();          // auth.users.id (null = system/public)
            $t->string('user_login', 100)->nullable();
            $t->string('action', 20);                          // created | updated | deleted
            $t->string('auditable_type', 60);
            $t->string('auditable_id', 120)->nullable();
            $t->jsonb('changes')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestampTz('created_at')->useCurrent();

            $t->index(['auditable_type', 'auditable_id']);
            $t->index('created_at');
        });

        // TOTP secrets + recovery codes of CMS admins, encrypted at rest (never on auth.users).
        $this->create($schema, 'admin_security', function (Blueprint $t) {
            $t->uuid('user_id')->primary();                    // auth.users.id
            $t->text('app_authentication_secret')->nullable();
            $t->text('app_authentication_recovery_codes')->nullable();
            $t->timestamps();
        });

        $this->makeAuditLogAppendOnly();
    }

    /** UPDATE/DELETE/TRUNCATE on it.audit_log raise (outreach pattern). */
    private function makeAuditLogAppendOnly(): void
    {
        $db = DB::connection('it');

        $db->statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION it.audit_log_immutable()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'it.audit_log is append-only (% blocked)', TG_OP;
            END;
            $$
            SQL);

        $db->statement('DROP TRIGGER IF EXISTS audit_log_no_change ON it.audit_log');
        $db->statement(<<<'SQL'
            CREATE TRIGGER audit_log_no_change
            BEFORE UPDATE OR DELETE ON it.audit_log
            FOR EACH ROW EXECUTE FUNCTION it.audit_log_immutable()
            SQL);

        $db->statement('DROP TRIGGER IF EXISTS audit_log_no_truncate ON it.audit_log');
        $db->statement(<<<'SQL'
            CREATE TRIGGER audit_log_no_truncate
            BEFORE TRUNCATE ON it.audit_log
            FOR EACH STATEMENT EXECUTE FUNCTION it.audit_log_immutable()
            SQL);
    }

    /** Creates the table only if it does not exist (forward-only, re-runnable). */
    private function create(Builder $schema, string $table, callable $definition): void
    {
        if ($schema->hasTable($table)) {
            return;
        }

        $schema->create($table, $definition);
    }

    public function down(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $schema = Schema::connection('it');
        foreach ([
            'admin_security', 'audit_log', 'settings', 'leads', 'faqs', 'news_posts', 'events',
            'projects', 'companies', 'startups', 'education_centers', 'partners', 'residents',
            'facts', 'sections', 'pages', 'media_assets',
        ] as $table) {
            $schema->dropIfExists($table);
        }
        DB::connection('it')->statement('DROP FUNCTION IF EXISTS it.audit_log_immutable()');
        // The schema itself is kept (never dropped automatically).
    }
};
