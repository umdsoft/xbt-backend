<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\SitePages;

use App\Domains\It\Filament\Resources\SitePages\Pages\CreateSitePage;
use App\Domains\It\Filament\Resources\SitePages\Pages\EditSitePage;
use App\Domains\It\Filament\Resources\SitePages\Pages\ListSitePages;
use App\Domains\It\Filament\Resources\SitePages\Pages\ViewSitePage;
use App\Domains\It\Filament\Resources\SitePages\RelationManagers\SectionsRelationManager;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\SectionDataSchema;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Page;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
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

final class SitePageResource extends Resource
{
    protected static ?string $model = Page::class;

    protected static ?string $slug = 'pages';

    protected static ?string $modelLabel = 'page';

    protected static ?string $recordTitleAttribute = 'slug';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                TextInput::make('slug')
                    ->required()
                    ->maxLength(80)
                    ->regex('/^[a-z0-9-]+$/')
                    ->unique(ignoreRecord: true)
                    ->datalist(Page::SLUGS),
                TextInput::make('og_image_key')
                    ->label('Social (OG) image key')
                    ->maxLength(120)
                    ->regex('/^[a-z0-9_-]+$/')
                    ->datalist(static fn (): array => array_values(SectionDataSchema::imageKeys()))
                    ->helperText('Image key from content/images.yaml or the media library.'),
                ItForm::status('published'),
            ]),
            Translatable::make('title', 'Title', required: true, maxLength: 200),
            Translatable::make('seo_title', 'SEO title', maxLength: 60, helperText: '≤ 60 characters.'),
            Translatable::make('seo_description', 'SEO description', Translatable::TEXTAREA, maxLength: 200, helperText: '120–160 characters.'),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('slug')->searchable()->sortable(),
                TextColumn::make('title.en')->label('Title (EN)')->limit(60),
                TextColumn::make('sections_count')->counts('sections')->label('Sections'),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
                TextColumn::make('updated_at')->dateTime()->sortable(),
            ])
            ->defaultSort('slug')
            ->filters([
                SelectFilter::make('status')->options(ContentStatus::options()),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [SectionsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSitePages::route('/'),
            'create' => CreateSitePage::route('/create'),
            'view' => ViewSitePage::route('/{record}'),
            'edit' => EditSitePage::route('/{record}/edit'),
        ];
    }
}
