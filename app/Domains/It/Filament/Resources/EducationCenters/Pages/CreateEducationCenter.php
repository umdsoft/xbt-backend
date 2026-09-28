<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\EducationCenters\Pages;

use App\Domains\It\Filament\Resources\EducationCenters\EducationCenterResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateEducationCenter extends CreateRecord
{
    protected static string $resource = EducationCenterResource::class;
}
