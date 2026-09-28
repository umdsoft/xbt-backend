<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Support;

use App\Domains\It\Models\Section;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section as FormSection;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Section form: common copy fields + a `data` editor that adapts to `type`.
 * Changing the type clears `data` (its structure depends on the type).
 */
final class SectionForm
{
    /** @return list<Component> */
    public static function schema(): array
    {
        return [
            Grid::make(4)->schema([
                TextInput::make('key')
                    ->required()
                    ->maxLength(80)
                    ->regex('/^[a-z0-9_-]+$/')
                    ->helperText('Unique within the page (kebab/snake case).'),
                Select::make('type')
                    ->options(Section::TYPES)
                    ->required()
                    ->live()
                    ->afterStateUpdated(static function (Set $set, ?string $state): void {
                        $set('data', []);
                        $set('data_json', in_array($state, SectionDataSchema::JSON_TYPES, true) ? "{\n}" : null);
                    }),
                ItForm::sort(),
                ItForm::status(),
            ]),
            Translatable::make('eyebrow', 'Eyebrow'),
            Translatable::make('title', 'Title'),
            Translatable::make('body', 'Body', Translatable::MARKDOWN),
            FormSection::make('Type settings')
                ->description('Structure depends on the section type (CONTENT-MODEL.md).')
                ->schema([
                    Group::make(static fn (Get $get): array => SectionDataSchema::for($get('type')))
                        ->statePath('data')
                        ->key(static fn (Get $get): string => 'section-data-'.($get('type') ?? 'none')),
                    Textarea::make('data_json')
                        ->label('Data (JSON)')
                        ->rows(14)
                        ->visible(static fn (Get $get): bool => in_array($get('type'), SectionDataSchema::JSON_TYPES, true))
                        ->afterStateHydrated(static function (Textarea $component, ?Section $record): void {
                            if ($record !== null && in_array($record->type, SectionDataSchema::JSON_TYPES, true)) {
                                $component->state(json_encode($record->data ?? (object) [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                            }
                        })
                        ->rules([static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (SectionDataSchema::decodeJson(is_string($value) ? $value : null) === null) {
                                $fail('Data must be a valid JSON object.');
                            }
                        }]),
                ]),
        ];
    }

    /**
     * Before create/save: JSON-edited types take `data` from `data_json`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function mutate(array $data): array
    {
        if (in_array($data['type'] ?? null, SectionDataSchema::JSON_TYPES, true) && array_key_exists('data_json', $data)) {
            $data['data'] = SectionDataSchema::decodeJson($data['data_json']) ?? [];
        }

        unset($data['data_json']);
        $data['data'] = is_array($data['data'] ?? null) ? $data['data'] : [];

        return $data;
    }
}
