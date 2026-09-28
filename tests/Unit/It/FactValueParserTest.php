<?php

declare(strict_types=1);

namespace Tests\Unit\It;

use App\Domains\It\Support\FactValueParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FactValueParserTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: int|float|null, 2: string, 3: string}> */
    public static function values(): array
    {
        return [
            'plain integer' => ['98', 98, '', ''],
            'space-grouped with plus' => ['3 800+', 3800, '', '+'],
            'space-grouped' => ['1 090', 1090, '', ''],
            'nbsp-grouped' => ["1\u{00A0}090", 1090, '', ''],
            'dollar billions' => ['$4.3B', 4.3, '$', 'B'],
            'zero percent' => ['0%', 0, '', '%'],
            'decimal percent' => ['7.5%', 7.5, '', '%'],
            'decimal millions' => ['2.0M', 2.0, '', 'M'],
            'thousands K' => ['570K', 570, '', 'K'],
            'K plus' => ['1.6K+', 1.6, '', 'K+'],
            'up to percent' => ['up to 15%', 15, 'up to ', '%'],
            'up to dollars' => ['up to $50K', 50, 'up to $', 'K'],
            'over percent' => ['Over 80%', 80, 'Over ', '%'],
            'multiplier' => ['13x', 13, '', 'x'],
            'upper multiplier' => ['13X', 13, '', 'X'],
            'euro grouped' => ['€1 300 000', 1300000, '€', ''],
            'dollar grouped' => ['$10 000 000', 10000000, '$', ''],
            'billion usd words' => ['26.6 BLN USD', 26.6, '', ' BLN USD'],
            'million usd words' => ['1 110 Million USD', 1110, '', ' Million USD'],
            'square metres' => ['1 200 m²', 1200, '', ' m²'],
            'kilometres' => ['1 885 km', 1885, '', ' km'],
            'power with plus' => ['500+ MW', 500, '', '+ MW'],
            'days' => ['3 days', 3, '', ' days'],
            'rank' => ['#1', 1, '#', ''],
            'year' => ['1990', 1990, '', ''],
            'native int' => [42, 42, '', ''],
            'twelve-floor is not a counter' => ['12-floor', null, '', ''],
            'range' => ['$0.08-$0.12', null, '', ''],
            'phone number' => ['+998 88 253 18 88', null, '', ''],
            'rank with text' => ['#1 in Central Asia', null, '', ''],
            'date range' => ['17-18 May 2025', null, '', ''],
            'one plus one' => ['1+1', null, '', ''],
            'words' => ['No work permit required', null, '', ''],
            'dimensions' => ['650 × 400 m; walls up to 10 m', null, '', ''],
            'circa years' => ['c. 780 – c. 850', null, '', ''],
            'unicorn count' => ['2 Unicorns', null, '', ''],
            'ordinal' => ['6th Place', null, '', ''],
            'empty' => ['', null, '', ''],
            'null' => [null, null, '', ''],
        ];
    }

    #[DataProvider('values')]
    public function test_parses_counter_parts(mixed $value, int|float|null $number, string $prefix, string $suffix): void
    {
        $parsed = FactValueParser::parse($value);

        $this->assertSame($number, $parsed['number']);
        $this->assertSame($prefix, $parsed['prefix']);
        $this->assertSame($suffix, $parsed['suffix']);
    }

    public function test_stored_decimals_become_json_numbers(): void
    {
        $this->assertSame(98, FactValueParser::toJsonNumber('98.000000'));
        $this->assertSame(4.3, FactValueParser::toJsonNumber('4.300000'));
        $this->assertSame(0, FactValueParser::toJsonNumber('0.000000'));
        $this->assertNull(FactValueParser::toJsonNumber(null));
    }
}
