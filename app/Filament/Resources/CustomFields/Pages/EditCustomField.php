<?php

namespace App\Filament\Resources\CustomFields\Pages;

use App\Filament\Resources\CustomFields\CustomFieldResource;
use Spiggle\DynamicFields\Filament\Resources\CustomFields\Pages\EditCustomField as BaseEditCustomField;

class EditCustomField extends BaseEditCustomField
{
    protected static string $resource = CustomFieldResource::class;
}
