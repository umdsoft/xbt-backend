<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

/**
 * Splits a fact value into `number / prefix / suffix` for animated counters
 * (API-CONTRACT.md "facts"): "3 800+" -> 3800 / "" / "+", "$4.3B" -> 4.3 / "$" / "B".
 *
 * Only clean numeric forms are parsed: an optional currency/rank sign or a
 * short qualifier ("up to", "over"), one number (space-grouped thousands,
 * "." decimals) and an optional well-known unit. Anything else — ranges,
 * dates, phone numbers, "12-floor", "#1 in Central Asia" — gives number null.
 */
final class FactValueParser
{
    private const PATTERN = '/^
        (?<prefix>(?:(?:up\ to|over|about|approx\.?)\ )?[$€£\#~]?)
        (?<int>\d{1,3}(?:[\ \x{00A0}\x{202F}]\d{3})+|\d+)
        (?:\.(?<frac>\d+))?
        (?<suffix>.*)
    $/iux';

    /** Units allowed after the number (case-sensitive except where listed). */
    private const SUFFIX = '/^
        (?:\+|%|[KMB]\+?|[xX])?
        (?:
            \ (?:BLN|MLN|BN|MILLION|Million|million|BILLION|Billion|billion)(?:\ USD)?
          | \ (?:m²|sq\.m|km|ha|MW|GW|kWh)
          | \ (?:days?|DAYS?|months?|MONTHS?|years?|YEARS?)
        )?
    $/ux';

    /**
     * @return array{number: int|float|null, prefix: string, suffix: string}
     */
    public static function parse(mixed $value): array
    {
        if (is_int($value) || is_float($value)) {
            return ['number' => $value, 'prefix' => '', 'suffix' => ''];
        }

        $none = ['number' => null, 'prefix' => '', 'suffix' => ''];

        if (! is_string($value)) {
            return $none;
        }

        $text = trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $value));

        if ($text === '' || preg_match(self::PATTERN, $text, $m) !== 1) {
            return $none;
        }

        $suffix = $m['suffix'];
        if (preg_match(self::SUFFIX, $suffix) !== 1) {
            return $none;
        }

        $digits = str_replace(' ', '', $m['int']);
        $frac = $m['frac'] ?? '';

        $number = $frac === ''
            ? (int) $digits
            : (float) ($digits.'.'.$frac);

        return ['number' => $number, 'prefix' => $m['prefix'], 'suffix' => $suffix];
    }

    /** Stored decimal ("4.300000") -> int for whole numbers, float otherwise. */
    public static function toJsonNumber(mixed $stored): int|float|null
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        $float = (float) $stored;

        return floor($float) === $float && abs($float) < PHP_INT_MAX ? (int) $float : $float;
    }
}
