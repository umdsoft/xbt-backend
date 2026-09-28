<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Facts\Pages;

use App\Domains\It\Filament\Resources\Facts\FactResource;
use App\Domains\It\Models\Fact;
use App\Domains\It\Support\ContentStatus;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Publishing an unverified fact requires the "I checked the source" box
 * (form validation); the model then records verified_by / verified_at.
 */
final class EditFact extends EditRecord
{
    protected static string $resource = FactResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Fact $record */
        $record->fill($data);

        if ($record->getOriginal('status') === ContentStatus::UNVERIFIED && $record->status === ContentStatus::PUBLISHED) {
            $record->markVerified((string) Filament::auth()->id());
        }

        $record->save();

        return $record;
    }
}
