<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * IT portal RBAC. The role comes from the central identity
 * (auth.user_system_access.role for system `it`), permissions from the map
 * below (yoshlar/advisor pattern).
 *
 *   it_admin  — everything, including settings, users and the audit log.
 *   it_editor — content CRUD + publish, incoming requests read/update.
 *   it_viewer — read-only content; no incoming requests (PII), no settings.
 */
final class ItAccess
{
    public const SYSTEM_CODE = 'it';

    public const ADMIN = 'it_admin';

    public const EDITOR = 'it_editor';

    public const VIEWER = 'it_viewer';

    /** @var list<string> */
    public const ROLES = [self::ADMIN, self::EDITOR, self::VIEWER];

    /** @var array<string, string> */
    public const ROLE_NAMES = [
        self::ADMIN => 'Administrator',
        self::EDITOR => 'Editor',
        self::VIEWER => 'Viewer',
    ];

    public const CONTENT_VIEW = 'it.content.view';

    public const CONTENT_MANAGE = 'it.content.manage';

    public const CONTENT_PUBLISH = 'it.content.publish';

    public const CONTENT_DELETE = 'it.content.delete';

    public const LEADS_VIEW = 'it.leads.view';

    public const LEADS_MANAGE = 'it.leads.manage';

    public const LEADS_FORWARD = 'it.leads.forward';

    public const SETTINGS_MANAGE = 'it.settings.manage';

    public const USERS_MANAGE = 'it.users.manage';

    public const AUDIT_VIEW = 'it.audit.view';

    /** @var array<string, list<string>> */
    private const PERMISSIONS = [
        self::ADMIN => [
            self::CONTENT_VIEW, self::CONTENT_MANAGE, self::CONTENT_PUBLISH, self::CONTENT_DELETE,
            self::LEADS_VIEW, self::LEADS_MANAGE, self::LEADS_FORWARD,
            self::SETTINGS_MANAGE, self::USERS_MANAGE, self::AUDIT_VIEW,
        ],
        self::EDITOR => [
            self::CONTENT_VIEW, self::CONTENT_MANAGE, self::CONTENT_PUBLISH, self::CONTENT_DELETE,
            self::LEADS_VIEW, self::LEADS_MANAGE, self::LEADS_FORWARD,
        ],
        self::VIEWER => [
            self::CONTENT_VIEW,
        ],
    ];

    /** @var array<string, ?string> per-request memo, keyed by user id */
    private array $roleCache = [];

    public function roleFor(User $user): ?string
    {
        $id = (string) $user->getKey();

        if (! array_key_exists($id, $this->roleCache)) {
            $role = DB::connection('auth')->table('user_system_access as usa')
                ->join('systems as s', 's.id', '=', 'usa.system_id')
                ->where('usa.user_id', $id)
                ->where('usa.is_active', true)
                ->where('s.is_active', true)
                ->where('s.code', self::SYSTEM_CODE)
                ->value('usa.role');

            // A grant with an unknown role (typo, legacy value) gives no access.
            $this->roleCache[$id] = in_array($role, self::ROLES, true) ? $role : null;
        }

        return $this->roleCache[$id];
    }

    public function hasRole(User $user): bool
    {
        return $this->roleFor($user) !== null;
    }

    public function can(User $user, string $permission): bool
    {
        return in_array($permission, $this->permissionsFor($user), true);
    }

    /** @return list<string> */
    public function permissionsFor(User $user): array
    {
        $role = $this->roleFor($user);

        return $role === null ? [] : self::PERMISSIONS[$role];
    }

    /** @return list<string> */
    public static function permissionsForRole(string $role): array
    {
        return self::PERMISSIONS[$role] ?? [];
    }

    /** Active account with an it_* role — the only way into the CMS. */
    public function canEnterCms(User $user): bool
    {
        return (bool) $user->is_active && $this->hasRole($user);
    }

    public function forget(User $user): void
    {
        unset($this->roleCache[(string) $user->getKey()]);
    }
}
