<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\EducationCenters\Pages;

use App\Domains\It\Filament\Resources\EducationCenters\EducationCenterResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListEducationCenters extends ListRecords
{
    protected static string $resource = EducationCenterResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
