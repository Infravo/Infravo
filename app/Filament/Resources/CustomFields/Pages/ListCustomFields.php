<?php

namespace App\Filament\Resources\CustomFields\Pages;

use App\Filament\Resources\CustomFields\CustomFieldResource;
use Spiggle\DynamicFields\Filament\Resources\CustomFields\Pages\ListCustomFields as BaseListCustomFields;

class ListCustomFields extends BaseListCustomFields
{
    protected static string $resource = CustomFieldResource::class;
}
