<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\EducationCenters\Pages;

use App\Domains\It\Filament\Resources\EducationCenters\EducationCenterResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

final class EditEducationCenter extends EditRecord
{
    protected static string $resource = EducationCenterResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
