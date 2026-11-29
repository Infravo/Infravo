<?php

namespace App\Filament\Resources\CustomFields\Pages;

use App\Filament\Resources\CustomFields\CustomFieldResource;
use Spiggle\DynamicFields\Filament\Resources\CustomFields\Pages\CreateCustomField as BaseCreateCustomField;

class CreateCustomField extends BaseCreateCustomField
{
    protected static string $resource = CustomFieldResource::class;
}
