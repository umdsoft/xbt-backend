<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Auth;

use App\Domains\It\Models\ItAdminUser;
use App\Domains\It\Support\ItAccess;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

/**
 * Account page: shows who you are and manages MFA (TOTP + recovery codes).
 *
 * Name and password are NOT editable here: they belong to the central SSO
 * account used by every other system (changed via the platform account API).
 */
final class Profile extends EditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function content(Schema $schema): Schema
    {
        /** @var ItAdminUser $user */
        $user = Filament::auth()->user();
        $role = $user->itRole();

        return $schema->components([
            Section::make('Account')
                ->description('Name and password are managed centrally (SSO) and cannot be changed here.')
                ->schema([
                    Text::make('Login: '.$user->login),
                    Text::make('Name: '.$user->name),
                    Text::make('Role: '.($role !== null ? ItAccess::ROLE_NAMES[$role].' ('.$role.')' : '—')),
                ]),
            ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),
        ]);
    }
}
