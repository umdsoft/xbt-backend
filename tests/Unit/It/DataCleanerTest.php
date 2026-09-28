<?php

declare(strict_types=1);

namespace Tests\Unit\It;

use App\Domains\It\Services\Import\Canonical;
use App\Domains\It\Support\DataCleaner;
use PHPUnit\Framework\TestCase;

final class DataCleanerTest extends TestCase
{
    public function test_removes_empty_locale_maps_nulls_and_empty_lists(): void
    {
        $formState = [
            'image_key' => null,
            'sources' => [],
            'aside' => ['en' => null, 'ru' => '', 'uz' => null],
            'items' => [
                ['fact' => 'f1', 'caption' => ['en' => null, 'ru' => null, 'uz' => null], 'body' => ['en' => 'Text', 'ru' => null, 'uz' => null]],
                ['fact' => null, 'title' => ['en' => 'T']],
            ],
        ];

        $this->assertSame([
            'items' => [
                ['fact' => 'f1', 'body' => ['en' => 'Text', 'ru' => null, 'uz' => null]],
                ['title' => ['en' => 'T']],
            ],
        ], DataCleaner::clean($formState));
    }

    public function test_locale_field(): void
    {
        $this->assertNull(DataCleaner::localeField(['en' => null, 'ru' => null, 'uz' => null]));
        $this->assertSame(['en' => 'x', 'ru' => null], DataCleaner::localeField(['en' => 'x', 'ru' => null]));
        $this->assertNull(DataCleaner::localeField(null));
    }

    public function test_canonical_comparison_ignores_representation_noise(): void
    {
        $this->assertTrue(Canonical::same(null, ['en' => null, 'ru' => null, 'uz' => null]));
        $this->assertTrue(Canonical::same(['b' => 1, 'a' => [1, 2]], ['a' => [1, 2], 'b' => 1, 'c' => null]));
        $this->assertFalse(Canonical::same(['a' => [1, 2]], ['a' => [2, 1]]), 'list order matters');
        $this->assertFalse(Canonical::same('x', null));
        $this->assertTrue(Canonical::same(1920, 1920.0));
    }
}
