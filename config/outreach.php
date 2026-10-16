<?php

declare(strict_types=1);

/*
 * Outreach CRM (foreign IT investors) — docs/outreach/PLAN-crm.md §5.
 * All limits are enforced server-side; the MCP client cannot change them.
 */
return [
    'mcp' => [
        // Public path of the MCP endpoint (under the /api prefix).
        'path' => env('OUTREACH_MCP_PATH', 'mcp/outreach'),

        // Personal MCP tokens expire after this many days.
        'token_ttl_days' => (int) env('OUTREACH_MCP_TOKEN_TTL_DAYS', 90),

        // Every MCP request, per token.
        'rate_per_minute' => (int) env('OUTREACH_MCP_RATE_PER_MINUTE', 120),

        // Write tools only, per token owner.
        'writes_per_minute' => (int) env('OUTREACH_MCP_WRITES_PER_MINUTE', 60),
        'daily_write_cap' => (int) env('OUTREACH_MCP_DAILY_WRITE_CAP', 3000),

        // OAuth 2.1 for claude.ai / Claude Desktop custom connectors.
        'oauth' => [
            'access_ttl_minutes' => (int) env('OUTREACH_MCP_OAUTH_ACCESS_TTL', 60),
            'refresh_ttl_days' => (int) env('OUTREACH_MCP_OAUTH_REFRESH_TTL_DAYS', 30),
            'code_ttl_seconds' => 300,
            // https redirect_uri hosts accepted at client registration (and their subdomains).
            'redirect_hosts' => array_filter(explode(',', (string) env('OUTREACH_MCP_OAUTH_REDIRECT_HOSTS', 'claude.ai,claude.com'))),
            // http://localhost / 127.0.0.1 callbacks for CLI clients such as Claude Code.
            'allow_loopback' => (bool) env('OUTREACH_MCP_OAUTH_ALLOW_LOOPBACK', true),
        ],
    ],

    /*
     * Automatic sending of approved letters — docs/outreach/PLAN-send.md.
     */
    'send' => [
        // off  — nothing is sent (default; safe for every environment)
        // test — every letter goes to OUTREACH_SEND_TEST_RECIPIENT instead of the real address
        // live — real recipients; requires the sender identity below
        'mode' => env('OUTREACH_SEND_MODE', 'off'),
        'test_recipient' => env('OUTREACH_SEND_TEST_RECIPIENT'),

        // Letters per mailbox per day by warm-up week (index 0 = first week);
        // after the ramp each mailbox uses its own daily_cap_max.
        'warmup' => array_map('intval', explode(',', (string) env('OUTREACH_SEND_WARMUP', '10,20,30'))),

        // Days per warm-up step (7 = the ramp above moves weekly).
        'warmup_step_days' => (int) env('OUTREACH_SEND_WARMUP_STEP_DAYS', 7),

        // Daily counters reset at midnight in this zone.
        'cap_timezone' => env('OUTREACH_SEND_CAP_TIMEZONE', 'Asia/Tashkent'),

        // true = send around the clock every day, ignoring the business-hours window below.
        'always_open' => (bool) env('OUTREACH_SEND_ALWAYS_OPEN', false),

        // Recipient's business hours (recipient country's time zone), Mon–Fri.
        'window_start_hour' => (int) env('OUTREACH_SEND_WINDOW_START', 9),
        'window_end_hour' => (int) env('OUTREACH_SEND_WINDOW_END', 16),
        'default_recipient_timezone' => env('OUTREACH_SEND_DEFAULT_TZ', 'Europe/Berlin'),

        // Random pause between two letters from the same mailbox, seconds.
        'spacing_min' => (int) env('OUTREACH_SEND_SPACING_MIN', 180),
        'spacing_max' => (int) env('OUTREACH_SEND_SPACING_MAX', 420),

        // At most this many letters per recipient domain per day (all mailboxes).
        'per_domain_daily' => (int) env('OUTREACH_SEND_PER_DOMAIN_DAILY', 2),

        // Follow-ups: days after the FIRST letter was actually sent (SPEC §4.3: 0/4/10).
        'follow_up_days' => [2 => 4, 3 => 10],

        // Temporary SMTP failures: retry up to max_attempts, backing off.
        'max_attempts' => 3,
        'retry_minutes' => 30,

        // MX host suffixes whose domains wait instead of being mailed, while that
        // provider refuses our server (e.g. "google.com,googlemail.com" until Gmail
        // accepts the IP again). Held letters are re-checked every 3 hours.
        'hold_mx' => array_values(array_filter(array_map('trim', explode(',', (string) env('OUTREACH_HOLD_MX', ''))))),

        // Daily approval target shown in the queue while no mailbox capacity is configured.
        'default_daily_approvals' => (int) env('OUTREACH_DEFAULT_DAILY_APPROVALS', 50),

        // Letters in any 60 minutes, all mailboxes together: a number, "auto" (the day's
        // warm-up capacity spread over the window, see SendPace), or 0 = no hourly cap.
        'hourly_cap' => env('OUTREACH_SEND_HOURLY_CAP', '0'),

        // "auto" never paces below this many letters an hour.
        'hourly_min' => (int) env('OUTREACH_SEND_HOURLY_MIN', 20),

        // Letters sent per scheduler run (runs every minute).
        'batch' => (int) env('OUTREACH_SEND_BATCH', 10),

        // Circuit breaker: this many consecutive failed attempts stops everything.
        'breaker_consecutive_failures' => 5,

        // Preflight (outreach:send-preflight): the public IP letters leave from,
        // the name Mailcow introduces itself with, and the DKIM selector.
        'egress_ip' => env('OUTREACH_EGRESS_IP', '89.249.62.68'),
        'helo_name' => env('OUTREACH_HELO_NAME', 'mail.digital-xorazm.uz'),
        'dkim_selector' => env('OUTREACH_DKIM_SELECTOR', 'dkim'),
        // Public DNS-over-HTTPS resolver (bypasses /etc/hosts and the LAN resolver).
        'doh_url' => env('OUTREACH_DOH_URL', 'https://cloudflare-dns.com/dns-query'),
        'test_from' => env('OUTREACH_PREFLIGHT_FROM'),

        // Copy of each sent letter into the sending mailbox's Sent folder (IMAP APPEND), like a
        // mail client. Empty host = off. Best effort: never blocks sending.
        'sent_copy' => [
            'host' => env('OUTREACH_SENT_COPY_HOST', ''),
            'port' => (int) env('OUTREACH_SENT_COPY_PORT', 993),
            'encryption' => env('OUTREACH_SENT_COPY_ENCRYPTION', 'ssl'),
            'username' => env('OUTREACH_SENT_COPY_USERNAME'),
            'password' => env('OUTREACH_SENT_COPY_PASSWORD'),
            'folder' => env('OUTREACH_SENT_COPY_FOLDER', 'Sent'),
            'validate_cert' => (bool) env('OUTREACH_SENT_COPY_VALIDATE_CERT', true),
        ],

        // Envelope sender for bounces (a Mailcow mailbox read by the poller).
        'bounce_address' => env('OUTREACH_BOUNCE_ADDRESS'),

        // Real sender identity printed under every letter (SPEC §4.3). Only set
        // fields are shown; organization and address default to the regional
        // government and its seat (SenderIdentity). Live mode requires name,
        // title, organization and address.
        'identity' => [
            'name' => env('OUTREACH_SENDER_NAME'),
            'title' => env('OUTREACH_SENDER_TITLE'),
            'organization' => env('OUTREACH_SENDER_ORG'),
            'office' => env('OUTREACH_SENDER_OFFICE'),       // optional subline under the letterhead
            'address' => env('OUTREACH_SENDER_ADDRESS'),
            'phone' => env('OUTREACH_SENDER_PHONE'),         // optional
            'website' => env('OUTREACH_SENDER_WEBSITE'),     // optional, http(s)
        ],
    ],

    /*
     * Local-AI pipeline: found → verified → company facts → drafted series
     * (docs/superpowers/specs/2026-09-29-outreach-local-ai-pipeline-design.md).
     * Drafts only; a person approves every letter.
     */
    /*
     * ICP tiers that may receive letters: drafted, approved and sent (Support\LetterTiers).
     * Owner decision 2026-09-30: tier C too -- every verified tier C lead was waiting with
     * nobody writing to it. Comma list; unknown letters are ignored.
     */
    'letter_tiers' => array_values(array_intersect(
        ['A', 'B', 'C'],
        array_map('trim', explode(',', strtoupper((string) env('OUTREACH_LETTER_TIERS', 'A,B,C')))),
    )),

    /*
     * Countries whose companies are never written to (owner decision 2026-10-02: Russia and Belarus, sanctions
     * risk; Support\BlockedCountries). Refused on create and update, skipped by the pipeline, refused by drafting,
     * approval and sending, and archived as closed_restricted by outreach:archive-blocked-countries (daily 01:10
     * Asia/Tashkent). ISO 3166-1 alpha-2, comma list; an empty value blocks none.
     */
    'blocked_countries' => array_values(array_unique(array_filter(
        array_map('trim', explode(',', strtoupper((string) env('OUTREACH_BLOCKED_COUNTRIES', 'RU,BY')))),
        static fn (string $code): bool => preg_match('/^[A-Z]{2}$/', $code) === 1,
    ))),

    /*
     * Operator districts (owner decision 2026-10-13): the district advisor (advisor_tuman) of these districts works
     * leads like the viloyat advisor — every lead, approving letters and reply letters, classifying replies — but
     * gets nothing outside outreach and neither the sending controls (outreach.send_admin) nor MCP tokens
     * (outreach.mcp). master.districts.soato_code values, comma list; Shovot is 1733230. Empty: none.
     * Resolved in App\Domains\Advisor\Support\AdvisorAccess.
     */
    'operator_districts' => array_values(array_unique(array_filter(
        array_map('trim', explode(',', (string) env('OUTREACH_OPERATOR_DISTRICTS', ''))),
        static fn (string $code): bool => preg_match('/^\d{7}$/', $code) === 1,
    ))),

    'pipeline' => [
        // Off until the owner approves the letter texts and turns it on.
        'enabled' => (bool) env('OUTREACH_PIPELINE_ENABLED', false),
        // The AI-node on the owner's PC (the same node the mahalla module uses).
        'ai_node_url' => env('OUTREACH_AI_NODE_URL', env('MAHALLA_AI_NODE_URL', 'http://192.168.0.61:8077')),
        'ai_node_token' => env('OUTREACH_AI_NODE_TOKEN', env('MAHALLA_AI_NODE_TOKEN', '')),
        // Seconds Laravel waits for one node request. Stays at 120 s, above the overall 90 s deadline the node
        // puts on each request (it answers ok=false instead of running on), so a slow but healthy node is not
        // recorded as down. Keep this above the node's deadline if either changes.
        'timeout' => (int) env('OUTREACH_AI_NODE_TIMEOUT', 120),
        // How often outreach:pipeline runs, minutes (owner decision 2026-10-01: every 2 hours; at least 5).
        // The Sending page calls the pipeline stuck when no run finished for this long plus 45 minutes.
        'every_minutes' => (int) env('OUTREACH_PIPELINE_EVERY_MINUTES', 120),
        // Leads per run. With a run every 2 hours a run takes the whole queue; the run lock (2 h) still bounds it.
        'batch' => [
            'verify' => (int) env('OUTREACH_PIPELINE_BATCH_VERIFY', 200),
            'facts' => (int) env('OUTREACH_PIPELINE_BATCH_FACTS', 100),
            'draft' => (int) env('OUTREACH_PIPELINE_BATCH_DRAFT', 100),
        ],
        // Failed hook attempts before the deterministic no-facts sentence is used.
        'max_hook_attempts' => 3,
        // Shadow start (spec §10/§11): stop after this many local-AI series in total, so the owner reviews the
        // first ones before the pipeline goes on. On by default (30); only an explicit
        // OUTREACH_PIPELINE_DRAFT_LIMIT of 0 or negative lifts it (0 or negative = no limit;
        // an empty value keeps 30).
        'draft_limit' => is_numeric(env('OUTREACH_PIPELINE_DRAFT_LIMIT')) ? (int) env('OUTREACH_PIPELINE_DRAFT_LIMIT') : 30,
        // A stable public site read when 3 company sites in a row are unreachable: if it answers, the server reaches
        // the internet and those sites are the leads' own problem (dead domains, counted and parked after 3); if it
        // does not, the server's internet access or DNS is down and no lead is touched. Only a read that returns
        // page text counts; a bare hostname (no scheme, path or port) is required, anything else never answers.
        'canary_domain' => env('OUTREACH_PIPELINE_CANARY_DOMAIN', 'example.com'),
        // sha256 of each language's letter texts as the owner approved them
        // (php artisan outreach:letters-preview --fingerprints). A language that
        // is missing here, or whose texts changed since, is never drafted.
        // Approved by the owner on 2026-09-30 (all six languages).
        'approved_templates' => [
            'en' => '39a35e6113953a4cef27fcb83e14364bb8c3c64b710bdeb6fcd2de8a79d8f132',
            'ru' => '64fa0eff3f80466bce5215c122c948f88cf8e0bacdbce689bdc4f9144b0bc256',
            'tr' => '7d77be5177bd05d2ad968c00f973baf09af26d20928ac5635c937884e0d089ea',
            'az' => '6c630623a84d34b942c7a7abc6ac0aef1edb6d2a6968f742127460250c8529af',
            'de' => 'c9b428d8a1eafdccce1422e4ff7f10a45d54ea1053e953a33a2a0676d84b67e9',
            'zh' => '48b98f093f05419f512d3f73c1f8bd0cd7a1df909883671143aa891a64c7ff12',
        ],
    ],

    /*
     * Automatic sanctions screening (owner decision 2026-10-01): a pipeline step screens verified leads against the
     * OpenSanctions "sanctions" collection (OFAC, EU, UN, UK and others; CC BY-NC 4.0, government non-commercial use)
     * and marks `clear` only those no sanctioned company plausibly matches. Never `hit`: possible matches stay
     * `unchecked` for a person. The data is refreshed daily at 03:00 Asia/Tashkent (outreach:sanctions-refresh).
     */
    'sanctions' => [
        'enabled' => (bool) env('OUTREACH_SANCTIONS_ENABLED', true),
        // Leads screened per pipeline run.
        'batch' => (int) env('OUTREACH_SANCTIONS_BATCH', 500),
        // Data older than this (OpenSanctions' own updated_at) screens nothing.
        'max_age_days' => (int) env('OUTREACH_SANCTIONS_MAX_AGE_DAYS', 3),
        // https://data.opensanctions.org only; its index.json is read from the same directory.
        'url' => env('OUTREACH_SANCTIONS_URL', 'https://data.opensanctions.org/datasets/latest/sanctions/targets.simple.csv'),
        'path' => env('OUTREACH_SANCTIONS_PATH', storage_path('app/outreach/sanctions')),
        // Download cap and overall download time (the CSV is about 74 MB).
        'max_bytes' => (int) env('OUTREACH_SANCTIONS_MAX_BYTES', 300 * 1024 * 1024),
        'timeout' => (int) env('OUTREACH_SANCTIONS_TIMEOUT', 900),
    ],

    /*
     * Nightly tidy of «Топилди» (owner decision 2026-09-30, outreach:contacts-tidy, daily 01:00 Asia/Tashkent):
     * leads in «Топилди» for 3 or more days without a verified email get one from their own website, or are archived
     * as closed_no_contact. Leftovers of a night wait for the next one.
     */
    'tidy' => [
        'enabled' => (bool) env('OUTREACH_TIDY_ENABLED', true),
        // Leads per night, best ICP score first.
        'batch' => (int) env('OUTREACH_TIDY_BATCH', 300),
        // Wall-clock budget of a run, minutes: no lead is started after it.
        'minutes' => (int) env('OUTREACH_TIDY_MINUTES', 240),
        // An unverified address of the lead on the company's own domain (or a subdomain) whose domain has an MX
        // record is verified without reading the site (owner request 2026-10-16, reason own_domain_mx).
        'verify_own_domain' => (bool) env('OUTREACH_TIDY_VERIFY_OWN_DOMAIN', true),
    ],

    /*
     * Central outreach inbox on Mailcow: pool mailboxes forward replies and
     * bounces here; `outreach:poll-inbox` reads it every 5 minutes.
     * Empty host = poller disabled.
     */
    'inbox' => [
        'host' => env('OUTREACH_INBOX_HOST'),
        'port' => (int) env('OUTREACH_INBOX_PORT', 993),
        'encryption' => env('OUTREACH_INBOX_ENCRYPTION', 'ssl'),
        'username' => env('OUTREACH_INBOX_USERNAME'),
        'password' => env('OUTREACH_INBOX_PASSWORD'),
        'folder' => env('OUTREACH_INBOX_FOLDER', 'INBOX'),
        'validate_cert' => (bool) env('OUTREACH_INBOX_VALIDATE_CERT', true),
    ],
];
