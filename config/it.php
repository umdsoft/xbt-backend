<?php

declare(strict_types=1);

/*
 * IT investment portal (it.digital-xorazm.uz) — app/Domains/It.
 * Contract: it-digital-xorazm/docs/API-CONTRACT.md.
 */

$isDevEnv = in_array(env('APP_ENV'), ['local', 'testing'], true);

return [

    // Filament CMS path on the same host (nginx must proxy it to the platform).
    'admin_path' => env('IT_ADMIN_PATH', 'it-admin'),

    // Supported content locales; `en` is the fallback for every translatable field.
    'locales' => ['en', 'ru', 'uz'],

    'public' => [
        // Server-side cache TTL of a rendered public payload (seconds). Entries
        // are keyed by a content version that every CMS write bumps.
        'cache_ttl' => (int) env('IT_PUBLIC_CACHE_TTL', 3600),
        // Browser/CDN cache (Cache-Control: public, max-age=...).
        'max_age' => 60,
        // Read throttle per client IP.
        'per_minute' => (int) env('IT_PUBLIC_PER_MINUTE', 120),
        'news_per_page' => 12,
    ],

    'leads' => [
        'per_minute_ip' => 5,
        'per_day_ip' => 20,
        'per_day_email' => 3,
    ],

    // Cloudflare Turnstile. Local/testing default to Cloudflare's documented
    // always-pass test secret; production without a secret fails closed.
    'turnstile' => [
        'secret' => env('IT_TURNSTILE_SECRET', $isDevEnv ? '1x0000000000000000000000000000000AA' : null),
        'verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'timeout' => 5,
        // The widget's `action` (ContactForm.vue) and the hosts it may be solved on.
        // Production requires both to match; elsewhere they are checked when present.
        'action' => 'lead',
        'hostnames' => array_values(array_filter(array_map('trim', explode(',', (string) env('IT_TURNSTILE_HOSTNAMES', ''))))),
    ],

    // Lead -> Outreach CRM (advisor domain, in-process). Off by default.
    'crm' => [
        'forward_leads' => (bool) env('IT_FORWARD_LEADS_TO_CRM', false),
        // Advisor (auth.users.login) who owns companies created from web leads.
        // outreach_companies.owner_user_id is NOT NULL, so this is required
        // when forwarding is on.
        'owner_login' => env('IT_CRM_OWNER_LOGIN'),
    ],

    // Backend -> Nuxt cache revalidation webhook. Empty URL = no-op.
    'revalidate' => [
        'url' => env('IT_NUXT_REVALIDATE_URL'),
        'secret' => env('IT_REVALIDATE_SECRET'),
        'debounce_seconds' => 5,
        'timeout' => 5,
    ],

    'media' => [
        // CMS uploads (disk registered at runtime by ItServiceProvider).
        'disk' => 'it_public',
        'root' => storage_path('app/public/it'),
        // Public base URL of uploads. Production: the portal host, e.g.
        // https://it.digital-xorazm.uz/storage/it (nginx serves /storage/it/).
        'url' => rtrim((string) env('IT_MEDIA_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage/it'), '/'),
        // Seed images live in the frontend repo (apps/web/public/img) and are
        // served by Nuxt as /img/{file}-{width}.{ext}.
        'static_prefix' => env('IT_STATIC_IMG_PREFIX', '/img'),
        'static_widths' => [640, 960, 1280, 1920],   // must match scripts/lib/images-variants.ts
        // Livewire temporary uploads are capped at 12 MB by default.
        'max_upload_kb' => 10240,
    ],

    // Local-only dev accounts (ItDevSeeder). Generated when empty.
    'seed_password' => env('IT_SEED_PASSWORD'),
    // Where ItDevSeeder writes the dev logins (outside every repository).
    'dev_credentials_file' => env('IT_DEV_CREDENTIALS_FILE', dirname(base_path()).DIRECTORY_SEPARATOR.'it-dev-hisoblar.txt'),

];
