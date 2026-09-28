<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\MediaAssets;

use App\Domains\It\Filament\Resources\MediaAssets\Pages\CreateMediaAsset;
use App\Domains\It\Filament\Resources\MediaAssets\Pages\EditMediaAsset;
use App\Domains\It\Filament\Resources\MediaAssets\Pages\ListMediaAssets;
use App\Domains\It\Filament\Support\ItForm;
use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\MediaAsset;
use App\Domains\It\Support\ContentStatus;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

/**
 * Media library. Uploads go to the `it_public` disk (served at /storage/it/…);
 * seed images (disk `static`) live in the frontend repo and only their
 * licence data is editable here. Author + licence (+ URLs unless the licence
 * is "client") are mandatory; width/height are read from the file on save.
 */
final class MediaAssetResource extends Resource
{
    protected static ?string $model = MediaAsset::class;

    protected static ?string $slug = 'media';

    protected static ?string $modelLabel = 'media asset';

    protected static ?string $navigationLabel = 'Media library';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        $isStatic = static fn (Get $get): bool => $get('disk') === MediaAsset::DISK_STATIC;

        return $schema->components([
            Hidden::make('disk')->default(MediaAsset::DISK_UPLOAD),
            FileUpload::make('path')
                ->label('Image')
                ->disk(MediaAsset::DISK_UPLOAD)
                ->directory('media')
                ->visibility('public')
                ->image()
                // No SVG: /storage/it is served from the CMS origin, and an SVG
                // opened directly can run script (stored XSS).
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/avif'])
                ->maxSize((int) config('it.media.max_upload_kb', 15360))
                ->required()
                ->hidden($isStatic),
            Text::make(static fn (?MediaAsset $record): string => $record === null ? '' :
                'Seed image served by the frontend: '.rtrim((string) config('it.media.static_prefix'), '/').'/'.$record->path.'-{640,1280,1920}.{avif,webp,jpg}')
                ->visible($isStatic),
            Grid::make(3)->schema([
                TextInput::make('key')
                    ->label('Image key')
                    ->maxLength(120)
                    ->regex('/^[a-z0-9_-]+$/')
                    ->unique(ignoreRecord: true)
                    ->helperText('Optional; lets pages reference the image (image_key, og_image_key).'),
                ItForm::status('published'),
                ItForm::sort(),
            ]),
            Translatable::make('alt', 'Alt text', required: true, maxLength: 300),
            Section::make('Licence (shown on the credits page)')->columns(2)->schema([
                TextInput::make('author')->required()->maxLength(300),
                TextInput::make('license')->required()->maxLength(120)->datalist(['CC BY 4.0', 'CC BY-SA 4.0', 'CC0 1.0', 'Public domain', MediaAsset::LICENSE_CLIENT])
                    ->helperText('Use "client" for material supplied by the client (URLs then optional).')
                    ->live(onBlur: true),
                TextInput::make('license_url')->url()->maxLength(500)
                    ->required(static fn (Get $get): bool => $get('license') !== MediaAsset::LICENSE_CLIENT),
                TextInput::make('source_url')->url()->maxLength(500)
                    ->required(static fn (Get $get): bool => $get('license') !== MediaAsset::LICENSE_CLIENT),
                TextInput::make('commons_title')->maxLength(500),
                TextInput::make('place')->maxLength(500),
                TextInput::make('modifications')->maxLength(300)
                    ->helperText('Changes made to the original, e.g. "cropped, resized and re-encoded" (required by CC BY/BY-SA).'),
                TextInput::make('attribution')->maxLength(500)
                    ->helperText('Attribution line the source asks for, if any.'),
            ]),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('preview')
                    ->state(static fn (MediaAsset $record): ?string => $record->disk === MediaAsset::DISK_UPLOAD
                        ? Storage::disk(MediaAsset::DISK_UPLOAD)->url($record->path) : null)
                    ->square(),
                TextColumn::make('key')->searchable()->placeholder('—'),
                TextColumn::make('path')->limit(40)->searchable(),
                TextColumn::make('disk')->badge()->color('gray'),
                TextColumn::make('author')->limit(30)->searchable(),
                TextColumn::make('license'),
                TextColumn::make('width')->label('W×H')->formatStateUsing(static fn (MediaAsset $record): string => ($record->width ?? '?').'×'.($record->height ?? '?')),
                ItForm::statusColumn(),
            ])
            ->defaultSort('sort')
            ->filters([
                SelectFilter::make('disk')->options([MediaAsset::DISK_UPLOAD => 'Uploads', MediaAsset::DISK_STATIC => 'Seed (static)']),
                SelectFilter::make('status')->options(ContentStatus::options()),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMediaAssets::route('/'),
            'create' => CreateMediaAsset::route('/create'),
            'edit' => EditMediaAsset::route('/{record}/edit'),
        ];
    }
}
