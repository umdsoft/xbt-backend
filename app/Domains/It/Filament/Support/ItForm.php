<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Support;

use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Support\ContentStatus;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;

/** Form fields and table columns shared by the IT CMS resources. */
final class ItForm
{
    public static function status(string $default = ContentStatus::DRAFT): Select
    {
        return Select::make('status')
            ->options(ContentStatus::options())
            ->default($default)
            ->required()
            ->native(false);
    }

    public static function slug(): TextInput
    {
        return TextInput::make('slug')
            ->required()
            ->maxLength(160)
            ->regex('/^[a-z0-9_-]+$/')
            ->helperText('Lowercase letters, digits, "-" and "_". Used in public URLs.')
            ->unique(ignoreRecord: true);
    }

    public static function sort(): TextInput
    {
        return TextInput::make('sort')->numeric()->integer()->default(0)->required();
    }

    /** Status rule: an organisation is published only with its consent. */
    public static function consentRule(): Closure
    {
        return static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            if ($value === ContentStatus::PUBLISHED && ! $get('publish_consent')) {
                $fail('Publishing needs the organisation\'s consent (toggle "agreed to appear on the site").');
            }
        };
    }

    public static function consent(): Toggle
    {
        return Toggle::make('publish_consent')
            ->label('The organisation agreed to appear on the site')
            ->helperText('Required before publishing (content/templates: publish_consent = yes).');
    }

    /** Media picker (logo / cover) by key or file name. */
    public static function media(string $relationship, string $label): Select
    {
        return Select::make($relationship.'_id')
            ->label($label)
            ->relationship($relationship, 'path')
            ->getOptionLabelFromRecordUsing(static fn (MediaAsset $asset): string => self::mediaLabel($asset))
            ->searchable(['key', 'path', 'author'])
            ->preload()
            ->nullable();
    }

    public static function mediaLabel(MediaAsset $asset): string
    {
        return ($asset->key ?? basename($asset->path)).' ('.$asset->disk.')';
    }

    public static function statusColumn(): TextColumn
    {
        return TextColumn::make('status')
            ->badge()
            ->color(static fn (?string $state): string => ContentStatus::color($state))
            ->sortable();
    }

    /** "complete" or "incomplete: ru, uz" (locales that fall back to en). */
    public static function translationColumn(): TextColumn
    {
        return TextColumn::make('translation')
            ->label('Translation')
            ->badge()
            ->state(static function (Model $record): string {
                $missing = method_exists($record, 'missingTranslations') ? $record->missingTranslations() : [];

                return $missing === [] ? 'complete' : 'incomplete: '.implode(', ', $missing);
            })
            ->color(static fn (string $state): string => $state === 'complete' ? 'success' : 'warning');
    }
}
