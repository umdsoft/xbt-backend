<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\NewsPosts;

use App\Domains\It\Filament\Resources\NewsPosts\Pages\CreateNewsPost;
use App\Domains\It\Filament\Resources\NewsPosts\Pages\EditNewsPost;
use App\Domains\It\Filament\Resources\NewsPosts\Pages\ListNewsPosts;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\NewsPost;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

final class NewsPostResource extends Resource
{
    protected static ?string $model = NewsPost::class;

    protected static ?string $slug = 'news';

    protected static ?string $modelLabel = 'news post';

    protected static ?string $recordTitleAttribute = 'slug';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 80;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                ItForm::slug(),
                DateTimePicker::make('published_at')->seconds(false)->helperText('Hidden on the site until this time.'),
                ItForm::status(),
                ItForm::media('cover', 'Cover image'),
            ]),
            Translatable::make('title', 'Title', required: true, maxLength: 200),
            Translatable::make('excerpt', 'Excerpt', Translatable::TEXTAREA, maxLength: 500),
            Translatable::make('body', 'Body', Translatable::MARKDOWN),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title.en')->label('Title (EN)')->limit(60)->searchable(query: static fn ($query, string $search) => $query->whereRaw("title->>'en' ilike ?", ['%'.$search.'%'])),
                TextColumn::make('published_at')->dateTime()->sortable(),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->defaultSort('published_at', 'desc')
            ->filters([SelectFilter::make('status')->options(ContentStatus::options())])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListNewsPosts::route('/'),
            'create' => CreateNewsPost::route('/create'),
            'edit' => EditNewsPost::route('/{record}/edit'),
        ];
    }
}
