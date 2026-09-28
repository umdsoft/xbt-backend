<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Events;

use App\Domains\It\Filament\Resources\Events\Pages\CreateEvent;
use App\Domains\It\Filament\Resources\Events\Pages\EditEvent;
use App\Domains\It\Filament\Resources\Events\Pages\ListEvents;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Event;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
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

final class EventResource extends Resource
{
    protected static ?string $model = Event::class;

    protected static ?string $recordTitleAttribute = 'slug';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 70;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                ItForm::slug(),
                Select::make('type')->options(array_combine(Event::TYPES, Event::TYPES)),
                ItForm::status(),
                DateTimePicker::make('starts_at')->required()->seconds(false),
                DateTimePicker::make('ends_at')->seconds(false)->afterOrEqual('starts_at'),
                Select::make('format')->options(array_combine(Event::FORMATS, Event::FORMATS)),
                TextInput::make('city')->maxLength(120),
                TextInput::make('registration_url')->url()->maxLength(500),
                ItForm::sort(),
                ItForm::media('cover', 'Cover image'),
                Select::make('gallery')
                    ->label('Gallery')
                    ->multiple()
                    ->options(static fn (): array => MediaAsset::query()->orderBy('id')->get()
                        ->mapWithKeys(static fn (MediaAsset $a): array => [$a->id => ItForm::mediaLabel($a)])->all())
                    ->searchable()
                    ->columnSpan(2),
            ]),
            Translatable::make('title', 'Title', required: true, maxLength: 200),
            Translatable::make('description', 'Description', Translatable::MARKDOWN),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title.en')->label('Title (EN)')->searchable(query: static fn ($query, string $search) => $query->whereRaw("title->>'en' ilike ?", ['%'.$search.'%'])),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('starts_at')->dateTime()->sortable(),
                TextColumn::make('city'),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->defaultSort('starts_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(ContentStatus::options()),
                SelectFilter::make('type')->options(array_combine(Event::TYPES, Event::TYPES)),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEvents::route('/'),
            'create' => CreateEvent::route('/create'),
            'edit' => EditEvent::route('/{record}/edit'),
        ];
    }
}
