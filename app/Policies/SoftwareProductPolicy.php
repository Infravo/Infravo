<?php

namespace App\Policies;

use App\Models\SoftwareProduct;

class SoftwareProductPolicy extends OperationsPolicy
{
    protected string $model = SoftwareProduct::class;
}
