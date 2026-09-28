<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Http\Controllers;

use App\Domains\Advisor\Outreach\Services\OAuth\OAuthError;
use App\Domains\Advisor\Outreach\Services\OAuth\OAuthServer;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * OAuth 2.1 endpoints for the outreach MCP server (claude.ai / Claude Desktop
 * custom connector). The consent page asks a viloyat advisor to log in with
 * the platform login and explicitly allow access.
 */
class OAuthController extends Controller
{
    private const LOGIN_ATTEMPTS = 5;

    /** Parameters carried from the authorize request through the consent form. */
    private const AUTH_PARAMS = ['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource'];

    public function __construct(private readonly OAuthServer $oauth) {}

    public function protectedResource(): JsonResponse
    {
        return response()->json($this->oauth->protectedResourceMetadata());
    }

    public function authorizationServer(): JsonResponse
    {
        return response()->json($this->oauth->authorizationServerMetadata());
    }

    public function register(Request $request): JsonResponse
    {
        try {
            return response()->json($this->oauth->register((array) $request->json()->all()), 201)->header('Cache-Control', 'no-store');
        } catch (OAuthError $e) {
            return response()->json($e->toArray(), 400);
        }
    }

    public function showAuthorize(Request $request): Response|RedirectResponse
    {
        try {
            $req = $this->oauth->validateAuthorize($request->query());
        } catch (OAuthError $e) {
            return $this->fail($e, $request->query());
        }

        return $this->page($req['client']->client_name ?? $req['client']->client_id, $request->only(self::AUTH_PARAMS));
    }

    public function submitAuthorize(Request $request): Response|RedirectResponse
    {
        $params = $request->only(self::AUTH_PARAMS);
        try {
            $req = $this->oauth->validateAuthorize($params);
        } catch (OAuthError $e) {
            return $this->fail($e, $params);
        }
        $clientName = $req['client']->client_name ?? $req['client']->client_id;

        if ($request->input('decision') !== 'allow') {
            return redirect()->away($this->oauth->redirectWith($req['redirect_uri'], ['error' => 'access_denied', 'state' => $req['state']]));
        }

        $login = mb_strtolower(trim((string) $request->input('login')));
        $key = 'outreach-oauth-login:'.$request->ip().'|'.$login;
        if (RateLimiter::tooManyAttempts($key, self::LOGIN_ATTEMPTS)) {
            return $this->page($clientName, $params, 'Жуда кўп уриниш. '.RateLimiter::availableIn($key).' сониядан кейин қайта уриниб кўринг.', 429);
        }

        $user = User::query()->whereRaw('lower(login) = ?', [$login])->first();
        $ok = $user !== null && Hash::check((string) $request->input('password'), (string) $user->password) && $this->oauth->mayAuthorize($user);
        if (! $ok) {
            RateLimiter::hit($key, 60);

            // One message for every failure: do not reveal which logins exist or have MCP rights.
            return $this->page($clientName, $params, 'Логин ёки парол нотўғри, ёки бу ҳисобда MCP ҳуқуқи йўқ.', 401);
        }
        RateLimiter::clear($key);

        return redirect()->away($this->oauth->approve($user, $req, $request->ip()));
    }

    public function token(Request $request): JsonResponse
    {
        try {
            $body = $this->oauth->token($request->all(), $request->ip());

            return response()->json($body)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
        } catch (OAuthError $e) {
            return response()->json($e->toArray(), $e->status)->header('Cache-Control', 'no-store');
        }
    }

    /** @param  array<string, mixed>  $params */
    private function fail(OAuthError $e, array $params): Response|RedirectResponse
    {
        if ($e->redirectable) {
            return redirect()->away($this->oauth->redirectWith((string) $params['redirect_uri'], [
                'error' => $e->error, 'error_description' => $e->getMessage(), 'state' => isset($params['state']) ? (string) $params['state'] : null,
            ]));
        }

        return $this->html('Уланиш рад этилди', '<p>'.e($e->getMessage()).'</p>', 400);
    }

    /** @param  array<string, mixed>  $params */
    private function page(string $clientName, array $params, ?string $error = null, int $status = 200): Response
    {
        $hidden = '';
        foreach ($params as $k => $v) {
            if (is_string($v)) {
                $hidden .= '<input type="hidden" name="'.e($k).'" value="'.e($v).'">';
            }
        }
        $err = $error ? '<p class="err">'.e($error).'</p>' : '';
        $name = e($clientName);
        $csrf = e(csrf_token());
        $body = <<<HTML
            <p><strong>{$name}</strong> «Хорижий инвесторлар» CRM'ига MCP орқали уланмоқчи.</p>
            <ul>
              <li>Лидлар, давлатлар ва контактларни кўриш ва ёзиш;</li>
              <li>хат қораламаларини тайёрлаш ва жавобларни таҳлил қилиш.</li>
            </ul>
            <p class="note">Хат юбориш, тасдиқлаш ва ўчириш ҳуқуқи берилмайди. Уланишни исталган вақт
            «MCP токен» саҳифасида бекор қилишингиз мумкин.</p>
            {$err}
            <form method="post" action="/oauth/authorize">
              <input type="hidden" name="_token" value="{$csrf}">{$hidden}
              <label>Логин <input name="login" autocomplete="username" required></label>
              <label>Парол <input name="password" type="password" autocomplete="current-password" required></label>
              <div class="row">
                <button name="decision" value="allow" type="submit">Рухсат бериш</button>
                <button name="decision" value="deny" type="submit" class="ghost" formnovalidate>Рад этиш</button>
              </div>
            </form>
            HTML;

        return $this->html('Claude уланишига рухсат', $body, $status);
    }

    private function html(string $title, string $body, int $status): Response
    {
        $title = e($title);
        $html = <<<HTML
            <!doctype html><html lang="uz"><head><meta charset="utf-8">
            <meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
            <title>{$title}</title>
            <style>
              :root{color-scheme:light dark;--bg:#f6f8f7;--card:#fff;--ink:#1e293b;--muted:#64748b;--acc:#15803d;--line:#e2e8f0}
              @media (prefers-color-scheme:dark){:root{--bg:#0f172a;--card:#111c2e;--ink:#e2e8f0;--muted:#94a3b8;--line:#1e293b}}
              body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 system-ui,sans-serif}
              main{max-width:26rem;margin:10vh auto;padding:1.5rem;background:var(--card);border:1px solid var(--line);border-radius:12px}
              h1{font-size:1.15rem;margin:0 0 .75rem} ul{padding-left:1.1rem} .note{color:var(--muted);font-size:.85rem}
              label{display:block;margin:.6rem 0;font-size:.9rem} input{display:block;width:100%;box-sizing:border-box;margin-top:.25rem;padding:.55rem .6rem;border:1px solid var(--line);border-radius:8px;background:transparent;color:inherit;font:inherit}
              .row{display:flex;gap:.5rem;margin-top:1rem} button{flex:1;padding:.6rem;border:0;border-radius:8px;background:var(--acc);color:#fff;font:inherit;cursor:pointer}
              button.ghost{background:transparent;color:var(--ink);border:1px solid var(--line)} button:focus-visible,input:focus-visible{outline:2px solid var(--acc);outline-offset:2px}
              .err{color:#b91c1c;font-weight:600}
            </style></head><body><main><h1>{$title}</h1>{$body}</main></body></html>
            HTML;

        return response($html, $status)->header('Content-Type', 'text/html; charset=utf-8')
            ->header('X-Frame-Options', 'DENY')->header('Cache-Control', 'no-store');
    }
}
