<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * v1.3: `guvohnoma-beruvchi` roli (global, butun viloyat) + kadrlar-xodimi / tuman-admin
 * dan berish/chop/bekor/sozlama ruxsatlarini olib tashlash. IDEMPOTENT.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const ROLE = 'guvohnoma-beruvchi';

    private const MANAGE = ['guvohnoma.issue', 'guvohnoma.print', 'guvohnoma.revoke', 'guvohnoma.settings'];

    /** Beruvchi ruxsatlari: kadrlar.view — xodimni topish/rasmni ko'rish uchun. */
    private const ISSUER = ['guvohnoma.view', 'guvohnoma.issue', 'guvohnoma.print', 'guvohnoma.revoke', 'guvohnoma.settings', 'kadrlar.view'];

    private const DOWNGRADED = ['tuman-admin', 'kadrlar-xodimi'];

    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $db = DB::connection('hr');

        $db->transaction(function () use ($db) {
            $now = now();
            $permissionIds = [];
            foreach (self::ISSUER as $name) {
                $id = $db->table('permissions')->where('name', $name)->where('guard_name', self::GUARD)->value('id');
                if ($id === null) {
                    $id = (string) Str::uuid();
                    $db->table('permissions')->insert([
                        'id' => $id, 'name' => $name, 'guard_name' => self::GUARD,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                $permissionIds[$name] = $id;
            }

            $roleId = $db->table('roles')->where('name', self::ROLE)->where('guard_name', self::GUARD)->value('id');
            if ($roleId === null) {
                $roleId = (string) Str::uuid();
                $db->table('roles')->insert([
                    'id' => $roleId, 'name' => self::ROLE, 'guard_name' => self::GUARD,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            foreach (self::ISSUER as $name) {
                $exists = $db->table('role_has_permissions')
                    ->where('role_id', $roleId)->where('permission_id', $permissionIds[$name])->exists();
                if (! $exists) {
                    $db->table('role_has_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionIds[$name]]);
                }
            }

            $downgradedIds = $db->table('roles')->whereIn('name', self::DOWNGRADED)->where('guard_name', self::GUARD)->pluck('id')->all();
            $manageIds = array_intersect_key($permissionIds, array_flip(self::MANAGE));
            if ($downgradedIds !== []) {
                $db->table('role_has_permissions')
                    ->whereIn('role_id', $downgradedIds)
                    ->whereIn('permission_id', array_values($manageIds))
                    ->delete();
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $db = DB::connection('hr');

        $db->transaction(function () use ($db) {
            $manageIds = $db->table('permissions')->whereIn('name', self::MANAGE)->where('guard_name', self::GUARD)->pluck('id')->all();
            $roleIds = $db->table('roles')->whereIn('name', self::DOWNGRADED)->where('guard_name', self::GUARD)->pluck('id')->all();
            foreach ($roleIds as $roleId) {
                foreach ($manageIds as $permissionId) {
                    $exists = $db->table('role_has_permissions')
                        ->where('role_id', $roleId)->where('permission_id', $permissionId)->exists();
                    if (! $exists) {
                        $db->table('role_has_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
                    }
                }
            }

            // Cascade: role_has_permissions / model_has_roles qatorlari ham o'chadi.
            $db->table('roles')->where('name', self::ROLE)->where('guard_name', self::GUARD)->delete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
