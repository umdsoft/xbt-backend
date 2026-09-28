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
 * editor (comparison, scene) are edited as JSON (`data_json`, see SectionForm).
 * Keys not shown in a structured editor are preserved on save (SectionForm::mutate).
 */
final class SectionDataSchema
{
    /** Types edited as raw JSON (nested structures without a form editor). */
    public const JSON_TYPES = ['comparison', 'scene'];

    /**
     * Top-level `data` keys each structured editor owns. Keys outside this
     * list are preserved untouched when a section is saved in the CMS.
     *
     * @var array<string, list<string>>
     */
    public const KEYS = [
        'page_hero' => ['image_key', 'sources'],
        'rich_text' => ['aside', 'sources'],
        'stats' => ['items', 'sources'],
        'benefits' => ['items', 'source_note', 'sources'],
        'steps' => ['items', 'sources'],
        'cards' => ['items', 'sources'],
        'collection' => ['collection', 'filters', 'empty'],
        'faq' => ['category'],
        'timeline' => ['items', 'sources'],
        'gallery' => ['images'],
        'cta' => ['ctas'],
        'downloads' => ['items'],
    ];

    /** @return list<Component> */
    public static function for(?string $type): array
    {
        return match ($type) {
            'page_hero' => [self::imageKey('image_key', 'Hero image'), self::sources()],
            'rich_text' => [Translatable::make('aside', 'Aside', Translatable::MARKDOWN), self::sources()],
            'stats' => [self::items([
                self::fact()->required(),
                Translatable::make('caption', 'Caption (overrides the fact label)'),
            ]), self::sources()],
            'benefits' => [
                self::items([
                    self::fact(),
                    self::icon()->required(),
                    Translatable::make('title', 'Title', required: true),
                    Translatable::make('body', 'Body', Translatable::MARKDOWN),
                ]),
                Translatable::make('source_note', 'Source note (programme / valid as of)', Translatable::TEXTAREA),
                self::sources(),
            ],
            'steps' => [self::items([
                Translatable::make('title', 'Title', required: true),
                Translatable::make('body', 'Body', Translatable::MARKDOWN, required: true),
                Translatable::make('duration', 'Duration'),
                self::fact(),
            ]), self::sources()],
            'cards' => [self::items([
                self::icon(),
                Translatable::make('title', 'Title', required: true),
                Translatable::make('body', 'Body', Translatable::MARKDOWN, required: true),
                TextInput::make('href')->label('Link (locale-less, e.g. /it-park)')->maxLength(300),
                self::fact(),
            ]), self::sources()],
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
            ]), self::sources()],
            'gallery' => [
                TagsInput::make('images')->label('Images (image keys)')->reorderable()
                    ->suggestions(static fn (): array => array_values(self::imageKeys())),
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

    /** "Sources" line under a block: facts whose source/valid-as-of is shown. */
    private static function sources(): Repeater
    {
        return Repeater::make('sources')
            ->label('Sources (facts cited under the block)')
            ->schema([self::fact()->required()])
            ->reorderableWithButtons()
            ->collapsible()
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

    /**
     * Free text with suggestions: seed images are keyed in content/images.yaml
     * and may be referenced before they are imported into the media table.
     */
    private static function imageKey(string $name, string $label): TextInput
    {
        return TextInput::make($name)->label($label)->maxLength(120)->regex('/^[a-z0-9_-]+$/')
            ->datalist(static fn (): array => array_values(self::imageKeys()));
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
