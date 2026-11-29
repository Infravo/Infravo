<?php

namespace App\Filament\Plugins;

use App\Filament\Resources\CustomFields\CustomFieldResource;
use Filament\Panel;
use Spiggle\DynamicFields\Filament\DynamicFieldsPlugin as BaseDynamicFieldsPlugin;
use Spiggle\DynamicFields\Licensing\Filament\SpiggleLicensingPlugin;

class DynamicFieldsPlugin extends BaseDynamicFieldsPlugin
{
    public function register(Panel $panel): void
    {
        $panel->resources([CustomFieldResource::class]);
        $panel->plugin(SpiggleLicensingPlugin::make());
    }
}
