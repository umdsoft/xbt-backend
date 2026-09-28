<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\AuditEntries;

use App\Domains\It\Filament\Resources\AuditEntries\Pages\ListAuditEntries;
use App\Domains\It\Filament\Resources\AuditEntries\Pages\ViewAuditEntry;
use App\Domains\It\Models\AuditEntry;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** Read-only view of the append-only it.audit_log (admins only). */
final class AuditEntryResource extends Resource
{
    protected static ?string $model = AuditEntry::class;

    protected static ?string $slug = 'audit-log';

    protected static ?string $modelLabel = 'audit entry';

    protected static ?string $navigationLabel = 'Audit log';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 90;

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                TextEntry::make('created_at')->label('When')->dateTime(),
                TextEntry::make('user_login')->label('Who')->placeholder('system / public'),
                TextEntry::make('ip')->placeholder('—'),
                TextEntry::make('action')->badge(),
                TextEntry::make('auditable_type')->label('Record type'),
                TextEntry::make('auditable_id')->label('Record id'),
                TextEntry::make('changes')
                    ->label('Changes')
                    ->columnSpanFull()
                    ->state(static fn (AuditEntry $record): HtmlString => new HtmlString(
                        '<pre style="white-space:pre-wrap;font-size:12px">'
                        .e((string) json_encode($record->changes, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
                        .'</pre>'
                    )),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime()->sortable(),
                TextColumn::make('user_login')->label('Who')->placeholder('system / public')->searchable(),
                TextColumn::make('action')->badge()->color(static fn (string $state): string => match ($state) {
                    'created' => 'success',
                    'deleted' => 'danger',
                    default => 'warning',
                }),
                TextColumn::make('auditable_type')->label('Type'),
                TextColumn::make('auditable_id')->label('Record')->limit(40)->searchable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('action')->options(['created' => 'created', 'updated' => 'updated', 'deleted' => 'deleted']),
                SelectFilter::make('auditable_type')->label('Type')->options(static fn (): array => DB::connection('it')
                    ->table('audit_log')->distinct()->orderBy('auditable_type')->pluck('auditable_type', 'auditable_type')->all()),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAuditEntries::route('/'),
            'view' => ViewAuditEntry::route('/{record}'),
        ];
    }
}
