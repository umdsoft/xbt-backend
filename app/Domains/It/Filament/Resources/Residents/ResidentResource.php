<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Residents;

use App\Domains\It\Filament\Resources\Residents\Pages\CreateResident;
use App\Domains\It\Filament\Resources\Residents\Pages\EditResident;
use App\Domains\It\Filament\Resources\Residents\Pages\ListResidents;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Resident;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

final class ResidentResource extends Resource
{
    protected static ?string $model = Resident::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                TextInput::make('name')->required()->maxLength(200),
                ItForm::slug(),
                ItForm::status()->rules([ItForm::consentRule()]),
                TextInput::make('legal_name')->maxLength(200),
                TextInput::make('it_park_resident_id')->label('IT Park resident ID')->maxLength(60),
                TextInput::make('resident_since')->placeholder('YYYY-MM')->regex('/^\d{4}(-\d{2})?$/'),
                TextInput::make('sector')->maxLength(80),
                TextInput::make('sub_sector')->maxLength(80),
                TextInput::make('employees_count')->numeric()->integer()->minValue(0)->helperText('Size bucket is derived automatically.'),
                TextInput::make('district')->maxLength(120),
                TextInput::make('website')->url()->maxLength(300),
                ItForm::media('logo', 'Logo'),
                TagsInput::make('export_markets')->placeholder('KZ, RU, TR')->helperText('ISO 3166-1 alpha-2 codes.')->columnSpan(2),
                ItForm::sort(),
            ]),
            Translatable::make('description', 'Description', Translatable::MARKDOWN),
            Section::make('Internal (never public)')->columns(2)->schema([
                TextInput::make('contact_email')->email()->maxLength(254),
                ItForm::consent(),
            ]),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('sector')->sortable(),
                TextColumn::make('size_bucket')->label('Size')->badge()->color('gray'),
                TextColumn::make('district'),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->defaultSort('sort')
            ->filters([
                SelectFilter::make('status')->options(ContentStatus::options()),
                SelectFilter::make('size_bucket')->label('Size')->options(array_combine(Resident::SIZE_BUCKETS, Resident::SIZE_BUCKETS)),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListResidents::route('/'),
            'create' => CreateResident::route('/create'),
            'edit' => EditResident::route('/{record}/edit'),
        ];
    }
}
