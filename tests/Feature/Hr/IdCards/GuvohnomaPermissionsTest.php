<?php

declare(strict_types=1);

namespace Tests\Feature\Hr\IdCards;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Migration (2026_11_28_100002) yaratgan ruxsatlar rollarga berilganini tekshiradi.
 */
class GuvohnomaPermissionsTest extends TestCase
{
    private const ALL = ['guvohnoma.view', 'guvohnoma.issue', 'guvohnoma.print', 'guvohnoma.revoke', 'guvohnoma.settings'];

    /** @return array<string, array{0: string, 1: array<int, string>}> */
    public static function matrix(): array
    {
        return [
            'viloyat-admin' => ['viloyat-admin', self::ALL],
            // v1.3: berish/chop/bekor/sozlama faqat guvohnoma-beruvchi (+ viloyat-admin) da.
            'tuman-admin' => ['tuman-admin', ['guvohnoma.view']],
            'kadrlar-xodimi' => ['kadrlar-xodimi', ['guvohnoma.view']],
            'guvohnoma-beruvchi' => ['guvohnoma-beruvchi', self::ALL],
            'hokim-maslahatchisi' => ['hokim-maslahatchisi', ['guvohnoma.view']],
            'hokim-orinbosari' => ['hokim-orinbosari', ['guvohnoma.view']],
            'axborot-tahlil' => ['axborot-tahlil', ['guvohnoma.view']],
        ];
    }

    public function test_permissions_exist_with_web_guard(): void
    {
        foreach (self::ALL as $name) {
            $this->assertTrue(
                DB::connection('hr')->table('permissions')->where('name', $name)->where('guard_name', 'web')->exists(),
                "{$name} yo'q",
            );
        }
    }

    /** @param array<int, string> $expected */
    #[DataProvider('matrix')]
    public function test_role_has_expected_guvohnoma_permissions(string $role, array $expected): void
    {
        $roleId = DB::connection('hr')->table('roles')->where('name', $role)->where('guard_name', 'web')->value('id');
        if ($roleId === null) {
            $this->markTestSkipped("{$role} roli yo'q.");
        }

        $granted = DB::connection('hr')->table('role_has_permissions as rhp')
            ->join('permissions as p', 'p.id', '=', 'rhp.permission_id')
            ->where('rhp.role_id', $roleId)
            ->where('p.name', 'like', 'guvohnoma.%')
            ->pluck('p.name')->all();

        $this->assertEqualsCanonicalizing($expected, $granted);
    }

    public function test_roles_outside_the_matrix_have_none(): void
    {
        $count = DB::connection('hr')->table('role_has_permissions as rhp')
            ->join('permissions as p', 'p.id', '=', 'rhp.permission_id')
            ->join('roles as r', 'r.id', '=', 'rhp.role_id')
            ->where('p.name', 'like', 'guvohnoma.%')
            ->whereIn('r.name', ['mutaxassis', 'tuman-mutaxassis', 'kotibyat-mudiri', 'tashkilot-admin', 'tashkilot-xodimi', 'mahalla-yettiligi'])
            ->count();

        $this->assertSame(0, $count);
    }

    public function test_migration_is_idempotent(): void
    {
        $db = DB::connection('hr');
        $before = $db->table('role_has_permissions')->count();
        $permBefore = $db->table('permissions')->count();

        $migration = require base_path('database/migrations/2026_11_28_100002_create_guvohnoma_permissions.php');
        $db->beginTransaction();
        try {
            $migration->up();
            $migration->up();
            $this->assertSame($before, $db->table('role_has_permissions')->count());
            $this->assertSame($permBefore, $db->table('permissions')->count());
        } finally {
            $db->rollBack();
        }
    }
}
