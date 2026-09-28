<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Leads\Pages;

use App\Domains\It\Filament\Resources\Leads\LeadResource;
use Filament\Resources\Pages\ListRecords;

final class ListLeads extends ListRecords
{
    protected static string $resource = LeadResource::class;
}
