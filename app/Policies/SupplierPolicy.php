<?php

namespace App\Policies;

use App\Models\Supplier;

class SupplierPolicy extends OperationsPolicy
{
    protected string $model = Supplier::class;
}
