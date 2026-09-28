<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Companies;

use App\Domains\It\Filament\Resources\Companies\Pages\CreateCompany;
use App\Domains\It\Filament\Resources\Companies\Pages\EditCompany;
use App\Domains\It\Filament\Resources\Companies\Pages\ListCompanies;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Company;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

final class CompanyResource extends Resource
{
    protected static ?string $model = Company::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 50;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                TextInput::make('name')->required()->maxLength(200),
                ItForm::slug(),
                ItForm::status()->rules([ItForm::consentRule()]),
                TextInput::make('sector')->maxLength(80),
                TextInput::make('employees_count')->numeric()->integer()->minValue(0),
                TextInput::make('website')->url()->maxLength(300),
                ItForm::media('logo', 'Logo'),
                ItForm::sort(),
                ItForm::consent(),
            ]),
            Translatable::make('description', 'Description', Translatable::MARKDOWN),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('sector'),
                TextColumn::make('employees_count')->label('Employees'),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->defaultSort('sort')
            ->filters([SelectFilter::make('status')->options(ContentStatus::options())])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCompanies::route('/'),
            'create' => CreateCompany::route('/create'),
            'edit' => EditCompany::route('/{record}/edit'),
        ];
    }
}
