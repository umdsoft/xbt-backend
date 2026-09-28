<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Startups;

use App\Domains\It\Filament\Resources\Startups\Pages\CreateStartup;
use App\Domains\It\Filament\Resources\Startups\Pages\EditStartup;
use App\Domains\It\Filament\Resources\Startups\Pages\ListStartups;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Startup;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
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

final class StartupResource extends Resource
{
    protected static ?string $model = Startup::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                TextInput::make('name')->required()->maxLength(200),
                ItForm::slug(),
                ItForm::status()->rules([ItForm::consentRule()]),
                Select::make('stage')->options(array_combine(Startup::STAGES, Startup::STAGES)),
                TextInput::make('sector')->maxLength(80),
                TextInput::make('team_size')->numeric()->integer()->minValue(1),
                TextInput::make('founded_year')->numeric()->integer()->minValue(1990)->maxValue(2100),
                TextInput::make('website')->url()->maxLength(300),
                ItForm::media('logo', 'Logo'),
                CheckboxList::make('looking_for')->options(array_combine(Startup::LOOKING_FOR, Startup::LOOKING_FOR))->columns(3)->columnSpan(2),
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
                TextColumn::make('stage')->badge()->color('gray'),
                TextColumn::make('sector'),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->defaultSort('sort')
            ->filters([
                SelectFilter::make('status')->options(ContentStatus::options()),
                SelectFilter::make('stage')->options(array_combine(Startup::STAGES, Startup::STAGES)),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStartups::route('/'),
            'create' => CreateStartup::route('/create'),
            'edit' => EditStartup::route('/{record}/edit'),
        ];
    }
}
