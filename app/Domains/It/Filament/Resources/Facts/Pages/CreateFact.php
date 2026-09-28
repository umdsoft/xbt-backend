<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Facts\Pages;

use App\Domains\It\Filament\Resources\Facts\FactResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateFact extends CreateRecord
{
    protected static string $resource = FactResource::class;
}
