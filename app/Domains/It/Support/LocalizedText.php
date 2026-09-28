<?php

declare(strict_types=1);

namespace App\Domains\It\Support;

/**
 * Helpers for translatable values stored as `{en, ru, uz}` maps.
 *
 * "Complete" follows the API contract: a value is incomplete for a locale when
 * that locale is empty but `en` is not (i.e. the reader gets the fallback).
 * A field that is empty in every locale is not a missing translation.
 */
final class LocalizedText
{
    /** Resolve a stored value for `$locale`, falling back to `en`. */
    public static function resolve(mixed $value, string $locale): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value === '' ? null : $value;
        }

        if (! is_array($value)) {
            return is_scalar($value) ? (string) $value : null;
        }

        foreach ([$locale, Locale::FALLBACK] as $candidate) {
            $text = $value[$candidate] ?? null;
            if (is_string($text) && trim($text) !== '') {
                return $text;
            }
        }

        return null;
    }

    /** Did resolving `$value` for `$locale` fall back to `en`? */
    public static function fellBack(mixed $value, string $locale): bool
    {
        if ($locale === Locale::FALLBACK || ! is_array($value)) {
            return false;
        }

        return self::blank($value[$locale] ?? null) && ! self::blank($value[Locale::FALLBACK] ?? null);
    }

    /**
     * Locales (other than `en`) that fall back for this value.
     *
     * @return list<string>
     */
    public static function missingLocales(mixed $value): array
    {
        return array_values(array_filter(
            Locale::ALL,
            static fn (string $locale): bool => self::fellBack($value, $locale),
        ));
    }

    /**
     * Is `$value` a locale map (e.g. `{en: "...", ru: "..."}`) rather than
     * structural data? Lists are never maps.
     */
    public static function isMap(mixed $value): bool
    {
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            return false;
        }

        foreach ($value as $key => $text) {
            if (! in_array($key, Locale::ALL, true) || ! ($text === null || is_string($text))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Replace every locale map inside `$data` (any depth) by its resolved
     * string. `$complete` turns false when any of them fell back to `en`.
     */
    public static function resolveDeep(mixed $data, string $locale, bool &$complete): mixed
    {
        if (self::isMap($data)) {
            if (self::fellBack($data, $locale)) {
                $complete = false;
            }

            return self::resolve($data, $locale);
        }

        if (! is_array($data)) {
            return $data;
        }

        $out = [];
        foreach ($data as $key => $item) {
            $out[$key] = self::resolveDeep($item, $locale, $complete);
        }

        return $out;
    }

    /**
     * Locales missing anywhere inside `$data` (for the CMS "incomplete" badge).
     *
     * @return list<string>
     */
    public static function missingLocalesDeep(mixed $data): array
    {
        $missing = [];
        foreach (Locale::ALL as $locale) {
            $complete = true;
            self::resolveDeep($data, $locale, $complete);
            if (! $complete) {
                $missing[] = $locale;
            }
        }

        return $missing;
    }

    /**
     * Normalise user input to a full `{en, ru, uz}` map (blank strings -> null).
     *
     * @return array<string, ?string>
     */
    public static function normalize(mixed $value): array
    {
        $map = [];
        foreach (Locale::ALL as $locale) {
            $text = is_array($value) ? ($value[$locale] ?? null) : ($locale === Locale::FALLBACK ? $value : null);
            $map[$locale] = is_string($text) && trim($text) !== '' ? $text : null;
        }

        return $map;
    }

    private static function blank(mixed $text): bool
    {
        return ! is_string($text) || trim($text) === '';
    }
}
