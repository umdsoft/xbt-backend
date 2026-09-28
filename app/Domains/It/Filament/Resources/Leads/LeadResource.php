<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Leads;

use App\Domains\It\Filament\Resources\Leads\Pages\EditLead;
use App\Domains\It\Filament\Resources\Leads\Pages\ListLeads;
use App\Domains\It\Filament\Resources\Leads\Pages\ViewLead;
use App\Domains\It\Models\Lead;
use App\Domains\It\Services\Crm\CrmForwardBusy;
use App\Domains\It\Services\Crm\LeadCrmForwarder;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * "Incoming requests": contact-form leads. Editors/admins only (PII).
 * Workflow new -> contacted -> qualified -> closed | spam; "Forward to CRM"
 * pushes the lead into the Outreach CRM (when IT_FORWARD_LEADS_TO_CRM is on).
 */
final class LeadResource extends Resource
{
    protected static ?string $model = Lead::class;

    protected static ?string $slug = 'incoming-requests';

    protected static ?string $modelLabel = 'incoming request';

    protected static ?string $navigationLabel = 'Incoming requests';

    protected static ?string $recordTitleAttribute = 'company';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Requests';

    protected static ?int $navigationSort = 10;

    public static function getNavigationBadge(): ?string
    {
        $new = Lead::query()->where('status', Lead::STATUS_NEW)->count();

        return $new > 0 ? (string) $new : null;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('status')
                ->options(static fn (?Lead $record): array => $record === null
                    ? Lead::statusOptions()
                    : array_intersect_key(Lead::statusOptions(), array_flip([$record->status, ...Lead::TRANSITIONS[$record->status] ?? []])))
                ->required()
                ->native(false)
                ->helperText('new → contacted → qualified → closed; spam from new/contacted.'),
            Textarea::make('notes')->label('Internal notes')->rows(6)->maxLength(5000),
        ])->columns(1);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Request')->columns(3)->schema([
                TextEntry::make('company'),
                TextEntry::make('country'),
                TextEntry::make('sector')->badge()->color('gray'),
                TextEntry::make('team_size'),
                TextEntry::make('interest')->badge(),
                TextEntry::make('locale'),
                TextEntry::make('message')->placeholder('—')->columnSpanFull(),
                TextEntry::make('call_request')
                    ->label('Call request')
                    ->state(static fn (Lead $record): ?string => is_array($record->call_request) && isset($record->call_request['date'])
                        ? sprintf('%s %s–%s (%s)', $record->call_request['date'], $record->call_request['time_from'] ?? '?', $record->call_request['time_to'] ?? '?', $record->call_request['timezone'] ?? '?')
                        : null)
                    ->placeholder('—'),
            ]),
            Section::make('Contact')->columns(3)->schema([
                TextEntry::make('name'),
                TextEntry::make('email')->copyable(),
                TextEntry::make('phone')->placeholder('—'),
                TextEntry::make('consent_at')->dateTime(),
                TextEntry::make('created_at')->label('Received')->dateTime(),
            ]),
            Section::make('Handling')->columns(3)->schema([
                TextEntry::make('status')->badge()->color(static fn (string $state): string => self::statusColor($state)),
                TextEntry::make('notes')->placeholder('—')->columnSpan(2),
                TextEntry::make('crm_forwarded_at')->label('Forwarded to CRM')->dateTime()->placeholder('not forwarded'),
                TextEntry::make('crm_company_id')->label('CRM company')->placeholder('—'),
                TextEntry::make('crm_last_error')->label('Last CRM error')->placeholder('—')->color('danger'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Received')->dateTime()->sortable(),
                TextColumn::make('company')->searchable()->limit(30),
                TextColumn::make('country'),
                TextColumn::make('interest')->badge()->color('gray'),
                TextColumn::make('name')->searchable()->limit(25),
                TextColumn::make('email')->searchable()->limit(30),
                TextColumn::make('status')->badge()->color(static fn (string $state): string => self::statusColor($state)),
                IconColumn::make('crm_forwarded_at')->label('CRM')->boolean()
                    ->state(static fn (Lead $record): bool => $record->isForwarded()),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(Lead::statusOptions()),
                SelectFilter::make('interest')->options(array_combine(Lead::INTERESTS, Lead::INTERESTS)),
                TernaryFilter::make('forwarded')
                    ->label('Forwarded to CRM')
                    ->queries(
                        true: static fn (Builder $q) => $q->whereNotNull('crm_forwarded_at'),
                        false: static fn (Builder $q) => $q->whereNull('crm_forwarded_at'),
                    ),
            ])
            ->recordActions([ViewAction::make(), EditAction::make(), self::forwardAction()]);
    }

    public static function forwardAction(): Action
    {
        return Action::make('forwardToCrm')
            ->label('Forward to CRM')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->authorize('forward')
            ->visible(static fn (Lead $record): bool => (bool) config('it.crm.forward_leads') && ! $record->isForwarded())
            ->requiresConfirmation()
            ->modalDescription('Creates or updates the company and contact in the Outreach CRM and logs an inbound touch.')
            ->action(static function (Lead $record): void {
                try {
                    $result = app(LeadCrmForwarder::class)->forward($record->id);
                } catch (CrmForwardBusy) {
                    Notification::make()->title('Already being forwarded — try again in a minute.')->warning()->send();

                    return;
                } catch (\Throwable $e) {
                    report($e);
                    Notification::make()->title('Forwarding failed; the error was saved on the request.')->danger()->send();

                    return;
                }

                $notification = $result->isForwarded()
                    ? Notification::make()->title('Forwarded to the CRM.')->success()
                    : Notification::make()->title('Not forwarded: '.$result->reason)->body($result->message)->warning();
                $notification->send();
            });
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            Lead::STATUS_NEW => 'info',
            Lead::STATUS_CONTACTED => 'warning',
            Lead::STATUS_QUALIFIED => 'success',
            Lead::STATUS_SPAM => 'danger',
            default => 'gray',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'view' => ViewLead::route('/{record}'),
            'edit' => EditLead::route('/{record}/edit'),
        ];
    }
}
