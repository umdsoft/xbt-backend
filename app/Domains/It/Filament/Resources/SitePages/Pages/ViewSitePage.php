<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\SitePages\Pages;

use App\Domains\It\Filament\Resources\SitePages\SitePageResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

final class ViewSitePage extends ViewRecord
{
    protected static string $resource = SitePageResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()];
    }
}
