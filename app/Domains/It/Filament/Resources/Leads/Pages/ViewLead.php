<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Leads\Pages;

use App\Domains\It\Filament\Resources\Leads\LeadResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

final class ViewLead extends ViewRecord
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make(), LeadResource::forwardAction()];
    }
}
