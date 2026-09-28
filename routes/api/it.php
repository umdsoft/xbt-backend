<?php

declare(strict_types=1);

use App\Domains\It\Http\Controllers\LeadController;
use App\Domains\It\Http\Controllers\Public\PublicContentController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/*
 * IT investment portal (it.digital-xorazm.uz) — public API, API-CONTRACT.md.
 *
 * STATELESS: no session, no CSRF, whatever the Origin (Sanctum's stateful
 * middleware is removed here). Reads are throttled per IP (`it-public`),
 * the contact form by `it-leads` (5/min + 20/day per IP hash, 3/day per e-mail).
 */
Route::prefix('it')
    ->name('api.it.')
    ->withoutMiddleware([EnsureFrontendRequestsAreStateful::class])
    ->group(function () {
        Route::middleware('throttle:it-public')
            ->prefix('public')
            ->name('public.')
            ->controller(PublicContentController::class)
            ->group(function () {
                Route::get('/site', 'site')->name('site');
                Route::get('/facts', 'facts')->name('facts');
                Route::get('/pages/{slug}', 'page')->where('slug', '[a-z0-9-]{1,80}')->name('pages.show');
                Route::get('/residents', 'residents')->name('residents');
                Route::get('/partners', 'partners')->name('partners');
                Route::get('/education', 'education')->name('education');
                Route::get('/startups', 'startups')->name('startups');
                Route::get('/companies', 'companies')->name('companies');
                Route::get('/projects', 'projects')->name('projects');
                Route::get('/events', 'events')->name('events');
                Route::get('/events/{slug}', 'event')->where('slug', '[a-z0-9_-]{1,160}')->name('events.show');
                Route::get('/news', 'news')->name('news');
                Route::get('/news/{slug}', 'newsPost')->where('slug', '[a-z0-9_-]{1,160}')->name('news.show');
                Route::get('/faq', 'faq')->name('faq');
                Route::get('/credits', 'credits')->name('credits');
            });

        Route::post('/leads', [LeadController::class, 'store'])
            ->middleware('throttle:it-leads')
            ->name('leads.store');
    });
