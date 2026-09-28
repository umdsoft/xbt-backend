<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Events\Pages;

use App\Domains\It\Filament\Resources\Events\EventResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateEvent extends CreateRecord
{
    protected static string $resource = EventResource::class;
}
