<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

/**
 * Content locales of the portal. `en` is the fallback for every translatable
 * field (API-CONTRACT.md "Conventions").
 */
final class Locale
{
    public const FALLBACK = 'en';

    /** @var list<string> */
    public const ALL = ['en', 'ru', 'uz'];

    /** @var array<string, string> */
    public const LABELS = ['en' => 'EN', 'ru' => 'RU', 'uz' => 'UZ'];

    /** Unknown or missing values resolve to the fallback. */
    public static function resolve(mixed $value): string
    {
        return is_string($value) && in_array($value, self::ALL, true) ? $value : self::FALLBACK;
    }
}
