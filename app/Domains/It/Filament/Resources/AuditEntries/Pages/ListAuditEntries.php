<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\AuditEntries\Pages;

use App\Domains\It\Filament\Resources\AuditEntries\AuditEntryResource;
use Filament\Resources\Pages\ListRecords;

final class ListAuditEntries extends ListRecords
{
    protected static string $resource = AuditEntryResource::class;
}
