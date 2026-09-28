<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Leads\Pages;

use App\Domains\It\Filament\Resources\Leads\LeadResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

final class EditLead extends EditRecord
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }
}
