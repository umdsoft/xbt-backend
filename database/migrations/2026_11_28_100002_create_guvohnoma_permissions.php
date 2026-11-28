<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * guvohnoma.* ruxsatlarini yaratadi va rollarga beradi. IDEMPOTENT: mavjudini
 * qayta yaratmaydi, mavjud biriktirishni takrorlamaydi. Rol yo'q bo'lsa
 * (yangi baza) o'tkazib yuboriladi — RolePermissionSeeder to'ldiradi.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const VIEW = ['guvohnoma.view'];

    private const MANAGE = ['guvohnoma.issue', 'guvohnoma.print', 'guvohnoma.revoke', 'guvohnoma.settings'];

    /** @return array<string, array<int, string>> */
    private function matrix(): array
    {
        $all = array_merge(self::VIEW, self::MANAGE);

        return [
            'viloyat-admin' => $all,
            'tuman-admin' => self::VIEW, // v1.3: berish/chop/bekor/sozlama faqat guvohnoma-beruvchi
            'kadrlar-xodimi' => self::VIEW,
            'hokim-maslahatchisi' => self::VIEW,
            'hokim-orinbosari' => self::VIEW,
            'axborot-tahlil' => self::VIEW,
        ];
    }

    public function up(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        $db = DB::connection('hr');
        $now = now();

        $db->transaction(function () use ($db, $now) {
            $permissionIds = [];
            foreach (array_merge(self::VIEW, self::MANAGE) as $name) {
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

            foreach ($this->matrix() as $roleName => $permissions) {
                $roleId = $db->table('roles')->where('name', $roleName)->where('guard_name', self::GUARD)->value('id');
                if ($roleId === null) {
                    continue;
                }
                foreach ($permissions as $permission) {
                    $exists = $db->table('role_has_permissions')
                        ->where('role_id', $roleId)
                        ->where('permission_id', $permissionIds[$permission])
                        ->exists();
                    if (! $exists) {
                        $db->table('role_has_permissions')->insert([
                            'role_id' => $roleId, 'permission_id' => $permissionIds[$permission],
                        ]);
                    }
                }
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (config('database.default') !== 'pgsql') {
            return;
        }

        // Cascade: role_has_permissions / model_has_permissions qatorlari ham o'chadi.
        DB::connection('hr')->table('permissions')
            ->whereIn('name', array_merge(self::VIEW, self::MANAGE))
            ->where('guard_name', self::GUARD)
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
