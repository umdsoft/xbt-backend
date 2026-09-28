<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\SitePages\Pages;

use App\Domains\It\Filament\Resources\SitePages\SitePageResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateSitePage extends CreateRecord
{
    protected static string $resource = SitePageResource::class;
}
