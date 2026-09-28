<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\NewsPosts\Pages;

use App\Domains\It\Filament\Resources\NewsPosts\NewsPostResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateNewsPost extends CreateRecord
{
    protected static string $resource = NewsPostResource::class;
}
