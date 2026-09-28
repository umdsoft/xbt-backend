<?php

declare(strict_types=1);

use App\Domains\Advisor\Outreach\Http\Controllers\OAuthController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
 * OAuth 2.1 for the outreach MCP endpoint (claude.ai / Claude Desktop custom
 * connectors). Loaded from routes/web.php. The nested protected-resource route
 * name is the one laravel/mcp uses to build the WWW-Authenticate header.
 */
Route::get('/.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource'])
    ->name('mcp.oauth.protected-resource');
Route::get('/.well-known/oauth-protected-resource/{path}', [OAuthController::class, 'protectedResource'])
    ->where('path', '.*')->name('mcp.oauth.protected-resource.nested');
Route::get('/.well-known/oauth-authorization-server', [OAuthController::class, 'authorizationServer'])
    ->name('mcp.oauth.authorization-server');
Route::get('/.well-known/oauth-authorization-server/{path}', [OAuthController::class, 'authorizationServer'])
    ->where('path', '.*')->name('mcp.oauth.authorization-server.nested');

// Machine-to-machine endpoints: JSON/form bodies from the client, no browser session.
Route::post('/oauth/register', [OAuthController::class, 'register'])
    ->withoutMiddleware([PreventRequestForgery::class])->middleware('throttle:20,60')->name('outreach.oauth.register');
Route::post('/oauth/token', [OAuthController::class, 'token'])
    ->withoutMiddleware([PreventRequestForgery::class])->middleware('throttle:60,1')->name('outreach.oauth.token');

// Browser consent page (web middleware: session + CSRF).
Route::get('/oauth/authorize', [OAuthController::class, 'showAuthorize'])
    ->middleware('throttle:60,1')->name('outreach.oauth.authorize');
Route::post('/oauth/authorize', [OAuthController::class, 'submitAuthorize'])
    ->middleware('throttle:20,1')->name('outreach.oauth.authorize.submit');
