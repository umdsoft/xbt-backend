<?php

declare(strict_types=1);

namespace App\Domains\It\Models\Concerns;

use App\Domains\It\Support\Locale;
use App\Domains\It\Support\LocalizedText;

/**
 * Translatable jsonb fields stored as raw `{en, ru, uz}` arrays (Filament form
 * state binds to `field.en/field.ru/field.uz`, so no translatable package).
 *
 * The using model lists its fields in `protected array $localized`.
 */
trait HasLocalizedFields
{
    public function initializeHasLocalizedFields(): void
    {
        $this->mergeCasts(array_fill_keys($this->localizedFields(), 'array'));
    }

    /** @return list<string> */
    public function localizedFields(): array
    {
        return $this->localized ?? [];
    }

    public function localized(string $field, string $locale): ?string
    {
        return LocalizedText::resolve($this->getAttribute($field), $locale);
    }

    /** False when any translatable field falls back to `en` for `$locale`. */
    public function isLocaleComplete(string $locale): bool
    {
        foreach ($this->localizedFields() as $field) {
            if (LocalizedText::fellBack($this->getAttribute($field), $locale)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Locales that are incomplete for this record (CMS "incomplete" badge).
     *
     * @return list<string>
     */
    public function missingTranslations(): array
    {
        return array_values(array_filter(
            Locale::ALL,
            fn (string $locale): bool => ! $this->isLocaleComplete($locale),
        ));
    }

    public function isTranslationComplete(): bool
    {
        return $this->missingTranslations() === [];
    }
}
