<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Facts;

use App\Domains\It\Filament\Resources\Facts\Pages\CreateFact;
use App\Domains\It\Filament\Resources\Facts\Pages\EditFact;
use App\Domains\It\Filament\Resources\Facts\Pages\ListFacts;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Fact;
use App\Domains\It\Support\ContentStatus;
use App\Domains\It\Support\FactValueParser;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * Facts registry. Publishing rules (also enforced by the model):
 * a published fact needs a source; an `unverified` fact is published only
 * after the editor confirms the source was verified (recorded as verified_by).
 */
final class FactResource extends Resource
{
    protected static ?string $model = Fact::class;

    protected static ?string $recordTitleAttribute = 'id';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 20;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                TextInput::make('id')
                    ->label('Fact id')
                    ->required()
                    ->maxLength(120)
                    ->regex('/^[a-z0-9_.-]+$/')
                    ->unique(ignoreRecord: true)
                    ->disabledOn('edit')
                    ->helperText('Referenced from copy as {{fact:id}}. Cannot change later.'),
                ItForm::status(ContentStatus::UNVERIFIED)
                    ->live()
                    ->rules([static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        if ($value === ContentStatus::PUBLISHED && blank($get('source')) && blank($get('source_url'))) {
                            $fail('A published fact needs a source (document or URL).');
                        }
                    }]),
                Checkbox::make('confirm_verified')
                    ->label('I checked the source — this fact is verified')
                    ->helperText('Required to publish a fact that is currently unverified.')
                    ->accepted()
                    ->dehydrated(false)
                    ->visible(static fn (?Fact $record, Get $get): bool => $record?->status === ContentStatus::UNVERIFIED
                        && $get('status') === ContentStatus::PUBLISHED),
            ]),
            Translatable::make('value', 'Value', required: true, maxLength: 500,
                helperText: 'Counters are parsed from EN: "3 800+", "$4.3B", "7.5%".'),
            Text::make(static function (?Fact $record): string {
                if ($record === null) {
                    return 'Counter parts are derived from the English value on save.';
                }
                $number = FactValueParser::toJsonNumber($record->number);

                return $number === null
                    ? 'Counter: not numeric (shown as text).'
                    : sprintf('Counter: prefix "%s" · number %s · suffix "%s"', $record->prefix, $number, $record->suffix);
            }),
            Translatable::make('label', 'Label', required: true, maxLength: 500),
            Section::make('Source')->columns(2)->schema([
                Textarea::make('source')->rows(2)->helperText('Document and page, e.g. "docs/it-park/…pdf, p. 2".'),
                TextInput::make('source_title')->maxLength(500),
                TextInput::make('source_url')->url()->maxLength(1000),
                TextInput::make('valid_as_of')->maxLength(300),
                Textarea::make('quote')->rows(2)->columnSpanFull(),
            ]),
            Section::make('Classification')->columns(3)->schema([
                TextInput::make('scope')->maxLength(40)->datalist(['national', 'khorezm', 'other_region', 'other']),
                TextInput::make('category')->maxLength(60)->datalist(static fn (): array => self::distinct('category')),
                TextInput::make('region')->maxLength(120),
                ItForm::sort(),
                Textarea::make('notes')->rows(3)->columnSpanFull(),
            ]),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->searchable()->sortable()->limit(40),
                TextColumn::make('value.en')->label('Value')->limit(30)->searchable(query: static fn ($query, string $search) => $query->whereRaw("value->>'en' ilike ?", ['%'.$search.'%'])),
                TextColumn::make('label.en')->label('Label (EN)')->limit(50)->wrap(),
                ItForm::statusColumn(),
                TextColumn::make('scope')->badge()->color('gray')->sortable(),
                TextColumn::make('category')->sortable(),
                ItForm::translationColumn(),
                TextColumn::make('updated_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('sort')
            ->filters([
                SelectFilter::make('status')->options(ContentStatus::options()),
                SelectFilter::make('scope')->options(static fn (): array => self::distinct('scope')),
                SelectFilter::make('category')->options(static fn (): array => self::distinct('category')),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    /** @return array<string, string> */
    private static function distinct(string $column): array
    {
        return DB::connection('it')->table('facts')->whereNotNull($column)->distinct()->orderBy($column)
            ->pluck($column, $column)->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFacts::route('/'),
            'create' => CreateFact::route('/create'),
            'edit' => EditFact::route('/{record}/edit'),
        ];
    }
}
