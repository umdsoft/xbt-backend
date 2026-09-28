<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Projects\Pages;

use App\Domains\It\Filament\Resources\Projects\ProjectResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateProject extends CreateRecord
{
    protected static string $resource = ProjectResource::class;
}
