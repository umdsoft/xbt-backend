<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Companies\Pages;

use App\Domains\It\Filament\Resources\Companies\CompanyResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateCompany extends CreateRecord
{
    protected static string $resource = CompanyResource::class;
}
