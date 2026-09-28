<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Startups\Pages;

use App\Domains\It\Filament\Resources\Startups\StartupResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListStartups extends ListRecords
{
    protected static string $resource = StartupResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
