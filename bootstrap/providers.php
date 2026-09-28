<?php

use App\Domains\It\Filament\ItPanelProvider;
use App\Domains\It\Providers\ItServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HrServiceProvider;

return [
    AppServiceProvider::class,
    HrServiceProvider::class,
    ItServiceProvider::class,
    ItPanelProvider::class,
];
