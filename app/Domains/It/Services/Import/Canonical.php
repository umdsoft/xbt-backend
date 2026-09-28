<?php

declare(strict_types=1);

namespace App\Domains\It\Services\Import;

use App\Domains\It\Support\DataCleaner;

/**
 * Value comparison that ignores representation noise between YAML, CMS saves
 * and PostgreSQL: jsonb reorders object keys, empty strings / all-empty
 * locale maps mean null, null-valued keys mean absent (DataCleaner).
 */
final class Canonical
{
    public static function same(mixed $a, mixed $b): bool
    {
        return self::normalize(DataCleaner::clean($a)) === self::normalize(DataCleaner::clean($b));
    }

    public static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = array_map(self::normalize(...), $value);
            if (! array_is_list($out)) {
                ksort($out);
            }

            return $out;
        }

        if (is_string($value)) {
            return $value === '' ? null : $value;
        }

        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }

        return $value;
    }
}
