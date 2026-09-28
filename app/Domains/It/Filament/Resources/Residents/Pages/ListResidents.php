<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Residents\Pages;

use App\Domains\It\Filament\Resources\Residents\ResidentResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListResidents extends ListRecords
{
    protected static string $resource = ResidentResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
