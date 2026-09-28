<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\AuditEntries\Pages;

use App\Domains\It\Filament\Resources\AuditEntries\AuditEntryResource;
use Filament\Resources\Pages\ViewRecord;

final class ViewAuditEntry extends ViewRecord
{
    protected static string $resource = AuditEntryResource::class;
}
