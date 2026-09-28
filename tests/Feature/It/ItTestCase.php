<?php

declare(strict_types=1);

namespace Tests\Feature\It;

use App\Domains\It\Models\Fact;
use App\Domains\It\Models\ItAdminUser;
use App\Domains\It\Models\Page;
use App\Domains\It\Models\Section;
use App\Domains\It\Support\ContentStatus;
use App\Domains\It\Support\ItAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Base of the IT portal feature tests. Runs on the shared dev database inside
 * transactions on every touched connection (never RefreshDatabase). Test rows
 * use `test_` / `t-` prefixed keys so they never collide with seeded content.
 */
abstract class ItTestCase extends TestCase
{
    use DatabaseTransactions;

    /** @var array<int, string> */
    protected array $connectionsToTransact = ['pgsql', 'auth', 'it', 'advisor', 'master'];

    protected function itSystemId(): string
    {
        $auth = DB::connection('auth');
        $id = $auth->table('systems')->where('code', ItAccess::SYSTEM_CODE)->value('id');
        if ($id !== null) {
            return (string) $id;
        }

        $id = (string) Str::uuid();
        $auth->table('systems')->insert([
            'id' => $id, 'code' => ItAccess::SYSTEM_CODE, 'name' => 'IT investitsiya portali',
            'is_active' => true, 'sort_order' => 9, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Central user, optionally granted the `it` system with `$role`. */
    protected function makeUser(?string $role = null, bool $active = true, string $password = 'secret-password-123'): ItAdminUser
    {
        $userId = (string) Str::uuid();
        $now = now();

        DB::connection('auth')->table('users')->insert([
            'id' => $userId, 'login' => 'it_t_'.substr($userId, 0, 8), 'password' => bcrypt($password),
            'name' => 'IT test '.substr($userId, 0, 4), 'is_active' => $active,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        if ($role !== null) {
            DB::connection('auth')->table('user_system_access')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $userId, 'system_id' => $this->itSystemId(),
                'role' => $role, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return ItAdminUser::query()->findOrFail($userId);
    }

    /** @param  array<string, mixed>  $attrs */
    protected function makeFact(array $attrs = []): Fact
    {
        $fact = new Fact(array_merge([
            'id' => 'test_fact_'.Str::lower(Str::random(10)),
            'value' => ['en' => '3 800+', 'ru' => '3 800+', 'uz' => '3 800+'],
            'label' => ['en' => 'Test label', 'ru' => 'Тест', 'uz' => 'Test yorligʻi'],
            'source' => 'test source',
            'scope' => 'khorezm',
            'category' => 'ecosystem_stat',
            'status' => ContentStatus::PUBLISHED,
        ], $attrs));
        $fact->save();

        return $fact;
    }

    /** @param  array<string, mixed>  $attrs */
    protected function makePage(array $attrs = []): Page
    {
        return Page::query()->create(array_merge([
            'slug' => 't-'.Str::lower(Str::random(10)),
            'title' => ['en' => 'Test page', 'ru' => 'Тестовая страница', 'uz' => 'Sinov sahifasi'],
            'status' => ContentStatus::PUBLISHED,
        ], $attrs));
    }

    /** @param  array<string, mixed>  $attrs */
    protected function makeSection(Page $page, array $attrs = []): Section
    {
        return Section::query()->create(array_merge([
            'page_id' => $page->id,
            'key' => 'hero',
            'type' => 'page_hero',
            'sort' => 10,
            'title' => ['en' => 'Hero', 'ru' => 'Герой', 'uz' => 'Qahramon'],
            'data' => [],
            'status' => ContentStatus::PUBLISHED,
        ], $attrs));
    }

    protected function asCentralUser(ItAdminUser $user): User
    {
        return User::query()->findOrFail($user->id);
    }
}
