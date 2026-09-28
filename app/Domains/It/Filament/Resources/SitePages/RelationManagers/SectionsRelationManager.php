<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\SitePages\RelationManagers;

use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\SectionForm;
use App\Domains\It\Models\Section;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Sections of a page; the editor adapts to the section type. */
final class SectionsRelationManager extends RelationManager
{
    protected static string $relationship = 'sections';

    protected static ?string $recordTitleAttribute = 'key';

    public function form(Schema $schema): Schema
    {
        return $schema->components(SectionForm::schema())->columns(1);
    }

    public function table(Table $table): Table
    {
        return $table
            ->reorderable('sort')
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('sort')->sortable(),
                TextColumn::make('key')->searchable(),
                TextColumn::make('type')->badge()->formatStateUsing(static fn (string $state): string => Section::TYPES[$state] ?? $state),
                TextColumn::make('title.en')->label('Title (EN)')->limit(50),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->slideOver()
                    ->modalWidth(Width::SevenExtraLarge)
                    ->mutateDataUsing(static fn (array $data): array => SectionForm::mutate($data)),
            ])
            ->recordActions([
                ViewAction::make()->slideOver()->modalWidth(Width::SevenExtraLarge),
                EditAction::make()
                    ->slideOver()
                    ->modalWidth(Width::SevenExtraLarge)
                    ->mutateDataUsing(static fn (array $data, Section $record): array => SectionForm::mutate($data, $record)),
                DeleteAction::make(),
            ]);
    }
}
