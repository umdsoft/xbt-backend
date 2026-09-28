<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\EducationCenters;

use App\Domains\It\Filament\Resources\EducationCenters\Pages\CreateEducationCenter;
use App\Domains\It\Filament\Resources\EducationCenters\Pages\EditEducationCenter;
use App\Domains\It\Filament\Resources\EducationCenters\Pages\ListEducationCenters;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\EducationCenter;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

final class EducationCenterResource extends Resource
{
    protected static ?string $model = EducationCenter::class;

    protected static ?string $slug = 'education';

    protected static ?string $modelLabel = 'education centre';

    protected static ?string $recordTitleAttribute = 'slug';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAcademicCap;

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                ItForm::slug(),
                Select::make('type')->options(array_combine(EducationCenter::TYPES, EducationCenter::TYPES)),
                ItForm::status()->rules([ItForm::consentRule()]),
                TextInput::make('district')->maxLength(120),
                TextInput::make('website')->url()->maxLength(300),
                ItForm::media('logo', 'Logo'),
                TagsInput::make('programs')->columnSpan(2),
                TagsInput::make('languages')->placeholder('uz, ru, en'),
                TextInput::make('graduates_per_year')->numeric()->integer()->minValue(0),
                TextInput::make('graduates_year')->numeric()->integer()->minValue(1990)->maxValue(2100),
                ItForm::sort(),
                Textarea::make('graduates_source')->label('Graduates: source')->rows(2)->helperText('Numbers need a source.')->columnSpanFull(),
                ItForm::consent(),
            ]),
            Translatable::make('name', 'Name', required: true, maxLength: 200),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name.en')->label('Name (EN)')->searchable(query: static fn ($query, string $search) => $query->whereRaw("name->>'en' ilike ?", ['%'.$search.'%'])),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('district'),
                TextColumn::make('graduates_per_year')->label('Graduates/yr'),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->defaultSort('sort')
            ->filters([
                SelectFilter::make('status')->options(ContentStatus::options()),
                SelectFilter::make('type')->options(array_combine(EducationCenter::TYPES, EducationCenter::TYPES)),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEducationCenters::route('/'),
            'create' => CreateEducationCenter::route('/create'),
            'edit' => EditEducationCenter::route('/{record}/edit'),
        ];
    }
}
