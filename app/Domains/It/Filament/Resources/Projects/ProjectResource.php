<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Projects;

use App\Domains\It\Filament\Resources\Projects\Pages\CreateProject;
use App\Domains\It\Filament\Resources\Projects\Pages\EditProject;
use App\Domains\It\Filament\Resources\Projects\Pages\ListProjects;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Project;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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

final class ProjectResource extends Resource
{
    protected static ?string $model = Project::class;

    protected static ?string $recordTitleAttribute = 'slug';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?int $navigationSort = 60;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(3)->schema([
                ItForm::slug(),
                Select::make('stage')->options(array_combine(Project::STAGES, Project::STAGES)),
                ItForm::status()->rules([ItForm::consentRule()]),
                TextInput::make('sector')->maxLength(80),
                TextInput::make('investment_required_usd')->label('Investment required (USD)')->numeric()->integer()->minValue(0)
                    ->helperText('Needs a source document.'),
                TextInput::make('location')->maxLength(200),
                TextInput::make('land_or_building')->maxLength(300),
                ItForm::sort(),
                ItForm::consent(),
            ]),
            Translatable::make('title', 'Title', required: true, maxLength: 200),
            Translatable::make('description', 'Description', Translatable::MARKDOWN),
            Section::make('Internal (never public)')->columns(2)->schema([
                TextInput::make('contact')->maxLength(300),
                Textarea::make('source_document')->rows(2),
            ]),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title.en')->label('Title (EN)')->searchable(query: static fn ($query, string $search) => $query->whereRaw("title->>'en' ilike ?", ['%'.$search.'%'])),
                TextColumn::make('sector'),
                TextColumn::make('stage')->badge()->color('gray'),
                TextColumn::make('investment_required_usd')->label('USD')->numeric(),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->defaultSort('sort')
            ->filters([
                SelectFilter::make('status')->options(ContentStatus::options()),
                SelectFilter::make('stage')->options(array_combine(Project::STAGES, Project::STAGES)),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProjects::route('/'),
            'create' => CreateProject::route('/create'),
            'edit' => EditProject::route('/{record}/edit'),
        ];
    }
}
