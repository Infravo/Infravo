<?php

namespace App\Policies;

use App\Models\Asset;

class AssetPolicy extends OperationsPolicy
{
    protected string $model = Asset::class;
}
