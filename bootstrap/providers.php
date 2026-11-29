<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\InfravoPanelProvider;
use App\Providers\Filament\SupportPanelProvider;

return [
    AppServiceProvider::class,
    InfravoPanelProvider::class,
    SupportPanelProvider::class,
];
