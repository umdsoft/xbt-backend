<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Events\Pages;

use App\Domains\It\Filament\Resources\Events\EventResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

final class EditEvent extends EditRecord
{
    protected static string $resource = EventResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
