<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Facts\Pages;

use App\Domains\It\Filament\Resources\Facts\FactResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListFacts extends ListRecords
{
    protected static string $resource = FactResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
