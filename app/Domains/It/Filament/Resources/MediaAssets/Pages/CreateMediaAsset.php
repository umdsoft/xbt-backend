<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\MediaAssets\Pages;

use App\Domains\It\Filament\Resources\MediaAssets\MediaAssetResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateMediaAsset extends CreateRecord
{
    protected static string $resource = MediaAssetResource::class;
}
