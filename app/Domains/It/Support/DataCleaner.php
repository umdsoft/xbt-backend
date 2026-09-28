<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

/**
 * Removes representation noise from jsonb content so an unchanged CMS save
 * or re-import writes nothing new:
 *   - a locale map with no text (`{en: null, ru: "", uz: null}`) becomes null;
 *   - inside objects, null values and empty lists are dropped;
 *   - list items are cleaned but kept in order.
 */
final class DataCleaner
{
    public static function clean(mixed $value): mixed
    {
        if (LocalizedText::isMap($value)) {
            return self::isBlankMap($value) ? null : $value;
        }

        if (! is_array($value)) {
            return is_string($value) && trim($value) === '' ? null : $value;
        }

        if (array_is_list($value)) {
            return array_map(self::clean(...), $value);
        }

        $out = [];
        foreach ($value as $key => $item) {
            $clean = self::clean($item);
            if ($clean === null || $clean === []) {
                continue;
            }
            $out[$key] = $clean;
        }

        return $out;
    }

    /** A translatable field value: null when it holds no text in any locale. */
    public static function localeField(mixed $value): mixed
    {
        return LocalizedText::isMap($value) && self::isBlankMap($value) ? null : $value;
    }

    /** @param  array<string, mixed>  $map */
    private static function isBlankMap(array $map): bool
    {
        foreach ($map as $text) {
            if (is_string($text) && trim($text) !== '') {
                return false;
            }
        }

        return true;
    }
}
