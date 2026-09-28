<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Partners\Pages;

use App\Domains\It\Filament\Resources\Partners\PartnerResource;
use Filament\Resources\Pages\CreateRecord;

final class CreatePartner extends CreateRecord
{
    protected static string $resource = PartnerResource::class;
}
