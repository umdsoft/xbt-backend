<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Partners;

use App\Domains\It\Filament\Resources\Partners\Pages\CreatePartner;
use App\Domains\It\Filament\Resources\Partners\Pages\EditPartner;
use App\Domains\It\Filament\Resources\Partners\Pages\ListPartners;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Partner;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

final class PartnerResource extends Resource
{
    protected static ?string $model = Partner::class;

    protected static ?string $recordTitleAttribute = 'slug';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHandRaised;

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 20;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                ItForm::slug(),
                Select::make('type')->options(array_combine(Partner::TYPES, Partner::TYPES)),
                ItForm::status()->rules([ItForm::consentRule()]),
                TextInput::make('country')->length(2)->placeholder('UZ')->dehydrateStateUsing(static fn (?string $state): ?string => $state === null ? null : strtoupper($state)),
                TextInput::make('website')->url()->maxLength(300),
                ItForm::media('logo', 'Logo'),
                TextInput::make('contact_person_public')->label('Public contact person')->maxLength(200),
                ItForm::sort(),
                ItForm::consent(),
            ]),
            Translatable::make('name', 'Name', required: true, maxLength: 200),
            Translatable::make('description', 'Role / description', Translatable::MARKDOWN),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name.en')->label('Name (EN)')->searchable(query: static fn ($query, string $search) => $query->whereRaw("name->>'en' ilike ?", ['%'.$search.'%'])),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('country'),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->defaultSort('sort')
            ->filters([
                SelectFilter::make('status')->options(ContentStatus::options()),
                SelectFilter::make('type')->options(array_combine(Partner::TYPES, Partner::TYPES)),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPartners::route('/'),
            'create' => CreatePartner::route('/create'),
            'edit' => EditPartner::route('/{record}/edit'),
        ];
    }
}
