<?php

namespace App\Policies;

use App\Models\Budget;

class BudgetPolicy extends OperationsPolicy
{
    protected string $model = Budget::class;
}
