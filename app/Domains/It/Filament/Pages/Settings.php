<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Pages;

use App\Domains\It\Filament\Support\Translatable;
use App\Domains\It\Models\Setting;
use App\Domains\It\Support\ItAccess;
use App\Domains\It\Support\LocalizedText;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * Site settings (admins): contact block, feature flags, social links.
 * Served by GET /api/it/public/site.
 *
 * @property-read Schema $form
 */
final class Settings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 10;

    protected static ?string $title = 'Site settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && app(ItAccess::class)->can($user, ItAccess::SETTINGS_MANAGE);
    }

    public function mount(): void
    {
        $this->form->fill([
            Setting::CONTACT_EMAIL => Setting::get(Setting::CONTACT_EMAIL),
            Setting::CONTACT_PHONE => Setting::get(Setting::CONTACT_PHONE),
            Setting::CONTACT_ADDRESS => LocalizedText::normalize(Setting::get(Setting::CONTACT_ADDRESS)),
            Setting::SHOW_PDF_DOWNLOADS => (bool) Setting::get(Setting::SHOW_PDF_DOWNLOADS, false),
            Setting::SOCIAL => array_values((array) Setting::get(Setting::SOCIAL, [])),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Contact')->columns(2)->schema([
                    TextInput::make(Setting::CONTACT_EMAIL)->label('E-mail')->email()->maxLength(254),
                    TextInput::make(Setting::CONTACT_PHONE)->label('Phone')->maxLength(40),
                    Translatable::make(Setting::CONTACT_ADDRESS, 'Address', Translatable::TEXTAREA, maxLength: 500)->columnSpanFull(),
                ]),
                Section::make('Flags')->schema([
                    Toggle::make(Setting::SHOW_PDF_DOWNLOADS)->label('Show PDF downloads'),
                ]),
                Section::make('Social links')->schema([
                    Repeater::make(Setting::SOCIAL)->hiddenLabel()->schema([
                        Select::make('network')->options(array_combine(Setting::SOCIAL_NETWORKS, Setting::SOCIAL_NETWORKS))->required(),
                        TextInput::make('url')->url()->required()->maxLength(500),
                    ])->columns(2)->reorderableWithButtons()->defaultItems(0),
                ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save settings')->submit('save')])]),
        ]);
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        $data = $this->form->getState();

        DB::connection('it')->transaction(static function () use ($data): void {
            Setting::put(Setting::CONTACT_EMAIL, blank($data[Setting::CONTACT_EMAIL] ?? null) ? null : $data[Setting::CONTACT_EMAIL]);
            Setting::put(Setting::CONTACT_PHONE, blank($data[Setting::CONTACT_PHONE] ?? null) ? null : $data[Setting::CONTACT_PHONE]);
            Setting::put(Setting::CONTACT_ADDRESS, LocalizedText::normalize($data[Setting::CONTACT_ADDRESS] ?? null));
            Setting::put(Setting::SHOW_PDF_DOWNLOADS, (bool) ($data[Setting::SHOW_PDF_DOWNLOADS] ?? false));
            Setting::put(Setting::SOCIAL, array_values((array) ($data[Setting::SOCIAL] ?? [])));
        });

        Notification::make()->title('Settings saved.')->success()->send();
    }
}
