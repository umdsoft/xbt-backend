<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Support;

use App\Domains\It\Models\Fact;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Models\Section;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\Cache;

/**
 * Type-specific editor for `sections.data` (CONTENT-MODEL.md "Section types").
 * Fields are relative to the `data` state path. Types without a structured
 * editor (comparison) are edited as JSON (`data_json`, see SectionForm).
 */
final class SectionDataSchema
{
    /** Types edited as raw JSON. */
    public const JSON_TYPES = ['comparison'];

    /** @return list<Component> */
    public static function for(?string $type): array
    {
        return match ($type) {
            'page_hero' => [self::imageKey('image_key', 'Hero image')],
            'rich_text' => [Translatable::make('aside', 'Aside', Translatable::MARKDOWN)],
            'stats' => [self::items([
                self::fact()->required(),
                Translatable::make('caption', 'Caption (overrides the fact label)'),
            ])],
            'benefits' => [
                self::items([
                    self::fact(),
                    self::icon()->required(),
                    Translatable::make('title', 'Title', required: true),
                    Translatable::make('body', 'Body', Translatable::MARKDOWN),
                ]),
                Translatable::make('source_note', 'Source note (programme / valid as of)', Translatable::TEXTAREA),
            ],
            'steps' => [self::items([
                Translatable::make('title', 'Title', required: true),
                Translatable::make('body', 'Body', Translatable::MARKDOWN, required: true),
                Translatable::make('duration', 'Duration'),
            ])],
            'cards' => [self::items([
                self::icon(),
                Translatable::make('title', 'Title', required: true),
                Translatable::make('body', 'Body', Translatable::MARKDOWN, required: true),
                TextInput::make('href')->label('Link (locale-less, e.g. /it-park)')->maxLength(300),
            ])],
            'collection' => [
                Select::make('collection')->options(array_combine(Section::COLLECTIONS, Section::COLLECTIONS))->required(),
                TagsInput::make('filters')->helperText('Filter names shown above the list (e.g. sector, size).'),
                Translatable::make('empty', '"Coming soon" copy', Translatable::TEXTAREA),
            ],
            'faq' => [TextInput::make('category')->helperText('Only FAQ items of this category (empty = all).')],
            'timeline' => [self::items([
                Translatable::make('when', 'When', required: true),
                Translatable::make('title', 'Title', required: true),
                Translatable::make('body', 'Body', Translatable::MARKDOWN),
                self::fact(),
            ])],
            'gallery' => [
                Select::make('images')->label('Images (image keys)')->multiple()
                    ->options(static fn (): array => self::imageKeys())->searchable(),
            ],
            'cta' => [
                Repeater::make('ctas')->label('Buttons')->schema([
                    Translatable::make('label', 'Label', required: true),
                    TextInput::make('href')->required()->maxLength(300),
                    Select::make('variant')->options(['primary' => 'primary', 'secondary' => 'secondary'])->default('primary')->required(),
                ])->collapsible()->reorderableWithButtons()->defaultItems(1),
            ],
            'downloads' => [self::items([
                Translatable::make('title', 'Title', required: true),
                TextInput::make('file')->required()->maxLength(300)->helperText('Hidden unless the "show PDF downloads" setting is on.'),
            ])],
            'scene' => [
                Select::make('scene')->options(array_combine(Section::SCENES, Section::SCENES))->required(),
                TagsInput::make('markets')->helperText('ISO country codes (globe scene).'),
                TagsInput::make('flights')->helperText('Flight connections (globe scene).'),
            ],
            'contact_form', 'credits' => [Text::make('This section type has no settings.')],
            default => [],
        };
    }

    /** @param  list<Component>  $schema */
    private static function items(array $schema): Repeater
    {
        return Repeater::make('items')
            ->schema($schema)
            ->collapsible()
            ->reorderableWithButtons()
            ->defaultItems(0);
    }

    private static function fact(): Select
    {
        return Select::make('fact')
            ->label('Fact')
            ->options(static fn (): array => self::factOptions())
            ->searchable()
            ->helperText('Only published (verified) facts are shown on the site.');
    }

    private static function icon(): Select
    {
        return Select::make('icon')->options(array_combine(Section::ICONS, Section::ICONS))->searchable();
    }

    private static function imageKey(string $name, string $label): Select
    {
        return Select::make($name)->label($label)->options(static fn (): array => self::imageKeys())->searchable()->nullable();
    }

    /** @return array<string, string> fact id => "id — label (value) [status]" */
    public static function factOptions(): array
    {
        return Cache::driver('array')->rememberForever('it:filament:fact-options', static fn (): array => Fact::query()
            ->orderBy('id')
            ->get(['id', 'value', 'label', 'status'])
            ->mapWithKeys(static fn (Fact $fact): array => [
                $fact->id => sprintf(
                    '%s — %s (%s)%s',
                    $fact->id,
                    (string) ($fact->label['en'] ?? ''),
                    (string) ($fact->value['en'] ?? ''),
                    $fact->isPublished() ? '' : ' ['.$fact->status.']',
                ),
            ])
            ->all());
    }

    /** @return array<string, string> */
    public static function imageKeys(): array
    {
        return MediaAsset::query()->whereNotNull('key')->orderBy('key')->pluck('key', 'key')->all();
    }

    /** Validation of the JSON editor value. */
    public static function decodeJson(?string $json): ?array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }
}
