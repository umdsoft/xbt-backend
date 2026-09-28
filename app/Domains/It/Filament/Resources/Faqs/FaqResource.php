<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Faqs;

use App\Domains\It\Filament\Resources\Faqs\Pages\CreateFaq;
use App\Domains\It\Filament\Resources\Faqs\Pages\EditFaq;
use App\Domains\It\Filament\Resources\Faqs\Pages\ListFaqs;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Faq;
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
use Illuminate\Support\Facades\DB;
use UnitEnum;

final class FaqResource extends Resource
{
    protected static ?string $model = Faq::class;

    protected static ?string $modelLabel = 'FAQ item';

    protected static ?string $pluralModelLabel = 'FAQ';

    protected static ?string $recordTitleAttribute = 'key';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQuestionMarkCircle;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 30;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(4)->schema([
                TextInput::make('key')->required()->maxLength(120)->regex('/^[a-z0-9_-]+$/')->unique(ignoreRecord: true),
                TextInput::make('category')->maxLength(60)->datalist(static fn (): array => self::categories()),
                ItForm::sort(),
                ItForm::status('published'),
            ]),
            Translatable::make('question', 'Question', required: true, maxLength: 500),
            Translatable::make('answer', 'Answer', Translatable::MARKDOWN, required: true),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->reorderable('sort')
            ->columns([
                TextColumn::make('sort')->sortable(),
                TextColumn::make('question.en')->label('Question (EN)')->limit(70)->wrap(),
                TextColumn::make('category')->badge()->color('gray'),
                ItForm::statusColumn(),
                ItForm::translationColumn(),
            ])
            ->defaultSort('sort')
            ->filters([
                SelectFilter::make('status')->options(ContentStatus::options()),
                SelectFilter::make('category')->options(static fn (): array => self::categories()),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    /** @return array<string, string> */
    private static function categories(): array
    {
        return DB::connection('it')->table('faqs')->whereNotNull('category')->distinct()->orderBy('category')
            ->pluck('category', 'category')->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFaqs::route('/'),
            'create' => CreateFaq::route('/create'),
            'edit' => EditFaq::route('/{record}/edit'),
        ];
    }
}
