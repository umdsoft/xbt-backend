<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Residents\Pages;

use App\Domains\It\Filament\Resources\Residents\ResidentResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

final class EditResident extends EditRecord
{
    protected static string $resource = ResidentResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
