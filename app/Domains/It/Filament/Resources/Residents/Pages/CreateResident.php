<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Residents\Pages;

use App\Domains\It\Filament\Resources\Residents\ResidentResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateResident extends CreateRecord
{
    protected static string $resource = ResidentResource::class;
}
