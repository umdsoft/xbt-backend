<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Startups\Pages;

use App\Domains\It\Filament\Resources\Startups\StartupResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

final class EditStartup extends EditRecord
{
    protected static string $resource = StartupResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
