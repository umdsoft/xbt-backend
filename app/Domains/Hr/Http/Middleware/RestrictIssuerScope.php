<?php

declare(strict_types=1);

namespace App\Domains\Hr\Http\Middleware;

use App\Domains\Hr\Support\HrAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `guvohnoma-beruvchi` (GLOBAL rol) uchun deny-by-default allowlist.
 *
 * Rol global bo'lgani sababli hr.can: middleware'siz route'lar (dashboard,
 * topshiriqlar, murojaatlar, ...) tenantlararo ma'lumot berib yuborishi mumkin.
 * Foydalanuvchida FAQAT shu rol bo'lsa (boshqa rol yo'q) — quyidagi route
 * nomlaridan boshqasi 403. Qo'shimcha roli bor foydalanuvchi uchun xatti-harakat
 * o'zgarmaydi. hr.context'dan KEYIN ishlaydi.
 */
class RestrictIssuerScope
{
    public const ROLE = 'guvohnoma-beruvchi';

    private const PREFIX = 'api.hr.';

    /** Har qanday metod (route o'zi hr.can bilan himoyalangan). */
    private const ANY_METHOD = [
        'me',
        'tenant.switch',
        'employees.id-cards.index',
        'employees.id-cards.store',
        'id-cards.index',
        'id-cards.stats',
        'id-cards.candidates',
        'id-cards.renew',
        'id-cards.issue-batch',
        'id-cards.logo',
        'id-cards.signature',
        'id-cards.seal',
        'id-cards.events',
        'id-cards.printed',
        'id-cards.revoke',
        'id-card-settings.show',
        'id-card-settings.update',
        'id-card-settings.logo',
        'id-card-settings.signature',
        'id-card-settings.seal',
    ];

    /** Faqat o'qish (GET/HEAD). */
    private const READ_ONLY = [
        'employees.index',
        'employees.show',
        'employees.photo',
    ];

    public function __construct(private readonly HrAccess $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user() === null ? null : $this->access->actorOrNull();

        if ($actor === null || ! $this->isIssuerOnly($actor)) {
            return $next($request);
        }

        if ($this->isAllowed($request)) {
            return $next($request);
        }

        return response()->json(['message' => 'Бу бўлим гувоҳнома берувчи учун ёпиқ.'], 403);
    }

    private function isIssuerOnly(object $actor): bool
    {
        $roles = $actor->getRoleNames()->all();

        return $roles !== [] && array_diff($roles, [self::ROLE]) === [];
    }

    private function isAllowed(Request $request): bool
    {
        $name = $request->route()?->getName();
        if (! is_string($name) || ! str_starts_with($name, self::PREFIX)) {
            return false;
        }
        $short = substr($name, strlen(self::PREFIX));

        if (str_starts_with($short, 'catalogs.')) {
            return $request->isMethodSafe();
        }
        if (in_array($short, self::READ_ONLY, true)) {
            return $request->isMethodSafe();
        }

        return in_array($short, self::ANY_METHOD, true);
    }
}
