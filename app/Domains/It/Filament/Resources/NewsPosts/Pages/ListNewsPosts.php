<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\NewsPosts\Pages;

use App\Domains\It\Filament\Resources\NewsPosts\NewsPostResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

final class ListNewsPosts extends ListRecords
{
    protected static string $resource = NewsPostResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
