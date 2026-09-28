<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\SitePages\Pages;

use App\Domains\It\Filament\Resources\SitePages\SitePageResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListSitePages extends ListRecords
{
    protected static string $resource = SitePageResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
