<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Support;

use App\Domains\It\Support\Locale;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;

/**
 * EN / RU / UZ tabs for one translatable field, bound to `field.en`,
 * `field.ru`, `field.uz` (the raw jsonb map — no translatable package).
 *
 * A RU/UZ tab shows a "missing" badge while its text is empty but EN is not,
 * i.e. while the public site would fall back to English.
 */
final class Translatable
{
    public const TEXT = 'text';

    public const TEXTAREA = 'textarea';

    /** markdown-lite: paragraphs, **bold**, *italic*, [link](/path), - lists, {{fact:id}}. */
    public const MARKDOWN = 'markdown';

    public static function make(
        string $field,
        string $label,
        string $type = self::TEXT,
        bool $required = false,
        ?int $maxLength = null,
        ?string $helperText = null,
    ): Tabs {
        return Tabs::make($label)
            ->key('translatable-'.str_replace('.', '-', $field))
            ->tabs(array_map(
                static fn (string $locale): Tab => Tab::make(Locale::LABELS[$locale])
                    ->key('translatable-'.str_replace('.', '-', $field).'-'.$locale)
                    ->badge(static fn (Get $get): ?string => $locale !== Locale::FALLBACK
                        && blank($get("{$field}.{$locale}")) && filled($get("{$field}.en")) ? 'missing' : null)
                    ->badgeColor('warning')
                    ->schema([
                        self::input("{$field}.{$locale}", $type)
                            ->label($label.' ('.Locale::LABELS[$locale].')')
                            ->required($required && $locale === Locale::FALLBACK)
                            ->maxLength($maxLength)
                            ->helperText($locale === Locale::FALLBACK ? $helperText : null)
                            ->live(onBlur: true),
                    ]),
                Locale::ALL,
            ));
    }

    private static function input(string $path, string $type): Field
    {
        return match ($type) {
            self::TEXTAREA => Textarea::make($path)->rows(3)->autosize(),
            self::MARKDOWN => Textarea::make($path)->rows(8)->autosize()
                ->hint('markdown-lite · {{fact:id}} / {{fact:id|label}}'),
            default => TextInput::make($path),
        };
    }
}
