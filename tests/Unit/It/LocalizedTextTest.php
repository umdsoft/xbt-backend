<?php

declare(strict_types=1);

namespace Tests\Unit\It;

use App\Domains\It\Support\ItAccess;
use App\Domains\It\Support\LocalizedText;
use PHPUnit\Framework\TestCase;

final class LocalizedTextTest extends TestCase
{
    public function test_resolves_locale_with_en_fallback(): void
    {
        $map = ['en' => 'Hello', 'ru' => 'Привет', 'uz' => null];

        $this->assertSame('Привет', LocalizedText::resolve($map, 'ru'));
        $this->assertSame('Hello', LocalizedText::resolve($map, 'uz'));
        $this->assertTrue(LocalizedText::fellBack($map, 'uz'));
        $this->assertFalse(LocalizedText::fellBack($map, 'ru'));
        $this->assertFalse(LocalizedText::fellBack($map, 'en'));
        $this->assertSame(['uz'], LocalizedText::missingLocales($map));
    }

    public function test_fully_empty_field_is_not_a_missing_translation(): void
    {
        $this->assertFalse(LocalizedText::fellBack(['en' => null, 'ru' => null, 'uz' => null], 'ru'));
        $this->assertNull(LocalizedText::resolve(['en' => '', 'ru' => ''], 'ru'));
    }

    public function test_resolves_nested_maps_and_tracks_completeness(): void
    {
        $data = [
            'items' => [
                ['fact' => 'f1', 'caption' => ['en' => 'Residents', 'ru' => 'Резиденты', 'uz' => '']],
                ['icon' => 'tax', 'title' => ['en' => 'Tax']],
            ],
            'markets' => ['en', 'ru'],
        ];

        $complete = true;
        $ru = LocalizedText::resolveDeep($data, 'ru', $complete);

        $this->assertSame('Резиденты', $ru['items'][0]['caption']);
        $this->assertSame('Tax', $ru['items'][1]['title']);
        $this->assertSame(['en', 'ru'], $ru['markets'], 'lists are data, not locale maps');
        $this->assertFalse($complete);

        $this->assertSame(['ru', 'uz'], LocalizedText::missingLocalesDeep($data));
    }

    public function test_normalize_builds_full_map(): void
    {
        $this->assertSame(['en' => 'x', 'ru' => null, 'uz' => null], LocalizedText::normalize('x'));
        $this->assertSame(['en' => 'a', 'ru' => 'b', 'uz' => null], LocalizedText::normalize(['en' => 'a', 'ru' => 'b', 'uz' => ' ']));
    }

    public function test_permission_map(): void
    {
        $admin = ItAccess::permissionsForRole(ItAccess::ADMIN);
        $editor = ItAccess::permissionsForRole(ItAccess::EDITOR);
        $viewer = ItAccess::permissionsForRole(ItAccess::VIEWER);

        foreach ([ItAccess::SETTINGS_MANAGE, ItAccess::USERS_MANAGE, ItAccess::AUDIT_VIEW] as $adminOnly) {
            $this->assertContains($adminOnly, $admin);
            $this->assertNotContains($adminOnly, $editor);
            $this->assertNotContains($adminOnly, $viewer);
        }

        $this->assertContains(ItAccess::CONTENT_PUBLISH, $editor);
        $this->assertContains(ItAccess::LEADS_MANAGE, $editor);
        $this->assertSame([ItAccess::CONTENT_VIEW], $viewer, 'viewer: read-only content, no leads/PII');
        $this->assertSame([], ItAccess::permissionsForRole('unknown'));
    }
}
