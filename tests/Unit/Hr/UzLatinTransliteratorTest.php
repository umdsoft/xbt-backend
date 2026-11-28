<?php

declare(strict_types=1);

namespace Tests\Unit\Hr;

use App\Domains\Hr\Services\IdCards\UzLatinTransliterator as T;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UzLatinTransliteratorTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function cases(): array
    {
        return [
            'full name' => ['Раҳимов Азизбек Баҳодирович', 'Rahimov Azizbek Bahodirovich'],
            'organization' => ['Хоразм вилояти ҳокимлиги', 'Xorazm viloyati hokimligi'],
            'o‘' => ['Ўрозов', 'O‘rozov'],
            'g‘' => ['Ғайратов', 'G‘ayratov'],
            'yo' => ['Ёқубов', 'Yoqubov'],
            'mutaxassis' => ['Мутахассис', 'Mutaxassis'],
            'department' => ['Кадрлар бўлими', 'Kadrlar bo‘limi'],
            'e after consonant' => ['Эргашев', 'Ergashev'],
            'ye after vowel' => ['Сергеевич', 'Sergeyevich'],
            'ye at word start' => ['Елена', 'Yelena'],
            'Sh capitalized' => ['Шарофат', 'Sharofat'],
            'all caps' => ['ШАРОФАТ ЧОРИЕВ', 'SHAROFAT CHORIYEV'],
            'all caps o‘' => ['ЎЗБЕКИСТОН', 'O‘ZBEKISTON'],
            'ch/yu/ya' => ['Чориев Юсуф Яхё', 'Choriyev Yusuf Yaxyo'],
            'ts after vowel' => ['Федерация', 'Federatsiya'],
            'ts after consonant' => ['Курцов', 'Kursov'],
            'hard sign' => ['Мунтазам съезд', 'Muntazam s’ezd'],
            'soft sign dropped' => ['Ольга', 'Olga'],
            'hyphen words' => ['Ибн-Сино', 'Ibn-Sino'],
            'latin untouched' => ['Xorazm viloyati, 1-uy', 'Xorazm viloyati, 1-uy'],
            'already latin o‘' => ['O‘rozov', 'O‘rozov'],
            'single capital letter' => ['Ш.', 'Sh.'],
        ];
    }

    #[DataProvider('cases')]
    public function test_transliterates(string $in, string $expected): void
    {
        $this->assertSame($expected, T::transliterate($in));
    }

    public function test_null_and_empty_are_preserved(): void
    {
        $this->assertNull(T::transliterate(null));
        $this->assertSame('', T::transliterate(''));
    }

    public function test_is_idempotent(): void
    {
        $once = T::transliterate('Ўрозов Ғайрат Ёқубович');
        $this->assertSame($once, T::transliterate($once));
    }

    public function test_contains_cyrillic(): void
    {
        $this->assertTrue(T::containsCyrillic('Ҳоким'));
        $this->assertFalse(T::containsCyrillic('HOKIM'));
        $this->assertFalse(T::containsCyrillic(null));
    }
}
