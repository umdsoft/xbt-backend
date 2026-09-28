<?php

declare(strict_types=1);

namespace App\Domains\It\Filament\Resources\Faqs\Pages;

use App\Domains\It\Filament\Resources\Faqs\FaqResource;
use Filament\Resources\Pages\CreateRecord;

final class CreateFaq extends CreateRecord
{
    protected static string $resource = FaqResource::class;
}
