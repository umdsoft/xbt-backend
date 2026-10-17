<?php

declare(strict_types=1);

use App\Domains\Advisor\Outreach\Http\Controllers\ActivityController;
use App\Domains\Advisor\Outreach\Http\Controllers\ApprovalController;
use App\Domains\Advisor\Outreach\Http\Controllers\CompanyController;
use App\Domains\Advisor\Outreach\Http\Controllers\InboxController;
use App\Domains\Advisor\Outreach\Http\Controllers\LetterPreviewController;
use App\Domains\Advisor\Outreach\Http\Controllers\MailController;
use App\Domains\Advisor\Outreach\Http\Controllers\McpTokenController;
use App\Domains\Advisor\Outreach\Http\Controllers\ReferenceController;
use App\Domains\Advisor\Outreach\Http\Controllers\ReplyDraftRequestController;
use App\Domains\Advisor\Outreach\Http\Controllers\SanctionsReviewController;
use App\Domains\Advisor\Outreach\Http\Controllers\SendingController;
use App\Domains\Advisor\Outreach\Http\Controllers\UnsubscribeController;
use App\Domains\Advisor\Outreach\Mcp\AuthenticateMcpToken;
use App\Domains\Advisor\Outreach\Mcp\OutreachServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
 * ADVISOR — OUTREACH CRM (foreign IT investors). Contract:
 * docs/outreach/API-contract.md. Same guards as the rest of the advisor API;
 * per-permission and per-lead checks happen in OutreachGate.
 */
Route::middleware(['auth:sanctum', 'advisor'])
    ->prefix('advisor/outreach')
    ->name('api.advisor.outreach.')
    ->group(function () {
        Route::get('/countries', [ReferenceController::class, 'countries'])->name('countries');
        Route::post('/countries', [ReferenceController::class, 'saveCountry'])->name('countries.save');
        Route::get('/advisors', [ReferenceController::class, 'advisors'])->name('advisors');
        Route::get('/stats', [ReferenceController::class, 'stats'])->name('stats');
        Route::get('/stats/daily', [ReferenceController::class, 'daily'])->name('stats.daily');

        Route::get('/companies', [CompanyController::class, 'index'])->name('companies.index');
        Route::get('/companies/board', [CompanyController::class, 'board'])->name('companies.board');   // before {id}
        Route::post('/companies', [CompanyController::class, 'store'])->name('companies.store');
        Route::get('/companies/{id}', [CompanyController::class, 'show'])->name('companies.show');
        Route::post('/companies/{id}/stage', [CompanyController::class, 'stage'])->name('companies.stage');
        Route::post('/companies/{id}/owner', [CompanyController::class, 'owner'])->name('companies.owner');
        Route::get('/dedupe', [CompanyController::class, 'dedupe'])->name('dedupe');

        Route::post('/contacts', [ActivityController::class, 'contact'])->name('contacts.upsert');
        Route::post('/touches', [ActivityController::class, 'touch'])->name('touches.store');

        Route::get('/approvals', [ApprovalController::class, 'index'])->name('approvals.index');
        Route::get('/approvals/plan', [ApprovalController::class, 'plan'])->name('approvals.plan');
        Route::post('/approvals/bulk-approve', [ApprovalController::class, 'bulkApprove'])->name('approvals.bulk-approve');
        Route::post('/approvals/bulk-reject', [ApprovalController::class, 'bulkReject'])->name('approvals.bulk-reject');
        Route::patch('/messages/{id}', [ApprovalController::class, 'edit'])->name('messages.edit');
        Route::post('/messages/{id}/approve', [ApprovalController::class, 'approve'])->name('messages.approve');
        Route::post('/messages/{id}/reject', [ApprovalController::class, 'reject'])->name('messages.reject');
        // Rendered HTML letter (text/html) for approvers, scoped like leads — PLAN-send.md §7a.
        Route::get('/messages/{id}/preview', [LetterPreviewController::class, 'show'])->name('messages.preview');

        // Incoming mail, series, meetings, opt-out, sanctions (docs/outreach/API-contract.md "Mail").
        Route::get('/replies', [InboxController::class, 'index'])->name('replies.index');
        // «AI билан жавоб тайёрлаш» (outreach.approve): before /replies/{id}.
        Route::get('/replies/draft-request', [ReplyDraftRequestController::class, 'show'])->name('replies.draft-request');
        Route::post('/replies/draft-request', [ReplyDraftRequestController::class, 'store'])->name('replies.draft-request.store');
        Route::get('/replies/{id}', [InboxController::class, 'show'])->name('replies.show');
        Route::post('/replies/{id}/classify', [InboxController::class, 'classify'])->name('replies.classify');
        Route::post('/replies/{id}/handled', [InboxController::class, 'handled'])->name('replies.handled');
        // Reply letters («Жавоб хатлари»): approve = send now (outreach.approve, UI only); cancel drops the draft.
        Route::post('/replies/{id}/answer/approve', [InboxController::class, 'approveAnswer'])->name('replies.answer.approve');
        Route::post('/replies/{id}/answer/cancel', [InboxController::class, 'cancelAnswer'])->name('replies.answer.cancel');
        // Written by hand (outreach.approve, UI only): create/replace the person's draft; send=true approves and sends it.
        Route::post('/replies/{id}/answer/write', [InboxController::class, 'writeAnswer'])->name('replies.answer.write');
        Route::get('/companies/{id}/thread', [InboxController::class, 'thread'])->name('companies.thread');
        Route::post('/companies/{id}/sanctions', [MailController::class, 'sanctions'])->name('companies.sanctions');
        // Bulk review of the screening's possible matches (viloyat; clear only, never hit; no MCP tool).
        Route::get('/sanctions/review', [SanctionsReviewController::class, 'index'])->name('sanctions.review');
        Route::post('/sanctions/review/clear', [SanctionsReviewController::class, 'clear'])->name('sanctions.review.clear');
        Route::post('/contacts/{id}/unsubscribe', [MailController::class, 'unsubscribe'])->name('contacts.unsubscribe');
        Route::post('/series', [MailController::class, 'storeSeries'])->name('series.store');
        Route::get('/meetings', [MailController::class, 'meetings'])->name('meetings.index');
        Route::post('/meetings', [MailController::class, 'storeMeeting'])->name('meetings.store');
        Route::patch('/meetings/{id}', [MailController::class, 'updateMeeting'])->name('meetings.update');

        Route::get('/mcp-tokens', [McpTokenController::class, 'index'])->name('mcp-tokens.index');
        Route::post('/mcp-tokens', [McpTokenController::class, 'store'])->name('mcp-tokens.store');
        Route::post('/mcp-tokens/{id}/revoke', [McpTokenController::class, 'revoke'])->name('mcp-tokens.revoke');
        Route::get('/mcp-info', [McpTokenController::class, 'info'])->name('mcp-info');
    });

/*
 * MCP endpoint for Claude. Authenticated ONLY by an outreach MCP token (no
 * Sanctum, no session); a request budget per token on top of per-tool write
 * caps. See docs/outreach/README-mcp.md.
 */
Mcp::web(config('outreach.mcp.path'), OutreachServer::class)
    ->middleware([AuthenticateMcpToken::class, 'throttle:outreach-mcp'])
    ->name('api.outreach.mcp');

/*
 * Office-PC poller for «AI билан жавоб тайёрлаш» (ReplyDraftRequest): cheap REST, authenticated ONLY by an outreach
 * MCP token whose owner has outreach.approve; polled every 5 minutes by run-reply-drafts.ps1.
 */
Route::middleware([AuthenticateMcpToken::class, 'throttle:30,1'])
    ->prefix('outreach/agent')
    ->name('api.outreach.agent.')
    ->group(function () {
        Route::get('/reply-draft-request', [ReplyDraftRequestController::class, 'poll'])->name('reply-draft-request');
        Route::post('/reply-draft-request/take', [ReplyDraftRequestController::class, 'take'])->name('reply-draft-request.take');
    });

/*
 * Public one-click unsubscribe from outreach letters (RFC 8058). Signed URL,
 * no login; rate limited against abuse.
 */
Route::middleware(['signed', 'throttle:30,1'])->group(function () {
    Route::get('/outreach/unsubscribe/{contact}', [UnsubscribeController::class, 'show'])->name('api.outreach.unsubscribe');
    Route::post('/outreach/unsubscribe/{contact}', [UnsubscribeController::class, 'store'])->name('api.outreach.unsubscribe.store');
});

/*
 * Sending dashboard and controls (viloyat, `outreach.approve`) — PLAN-send.md §8–§9.
 */
Route::middleware(['auth:sanctum', 'advisor'])
    ->prefix('advisor/outreach/sending')
    ->name('api.advisor.outreach.sending.')
    ->group(function () {
        Route::get('/', [SendingController::class, 'overview'])->name('overview');
        Route::get('/undeliverable', [SendingController::class, 'undeliverable'])->name('undeliverable');
        Route::get('/pipeline', [SendingController::class, 'pipeline'])->name('pipeline');
        Route::post('/pipeline/run', [SendingController::class, 'requestPipeline'])->name('pipeline.run');
        Route::post('/pipeline/{id}/retry', [SendingController::class, 'retryPipeline'])->name('pipeline.retry');
        Route::post('/pause', [SendingController::class, 'pause'])->name('pause');
        Route::post('/resume', [SendingController::class, 'resume'])->name('resume');
        Route::post('/breaker/reset', [SendingController::class, 'resetBreaker'])->name('breaker.reset');
        Route::post('/senders', [SendingController::class, 'addSender'])->name('senders.store');
        Route::patch('/senders/{id}', [SendingController::class, 'updateSender'])->name('senders.update');
        Route::post('/messages/{id}/unqueue', [SendingController::class, 'unqueue'])->name('messages.unqueue');
        Route::post('/messages/{id}/resolve', [SendingController::class, 'resolveUnknown'])->name('messages.resolve');
    });
