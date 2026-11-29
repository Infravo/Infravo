<?php

namespace App\Policies;

use App\DomainAccess;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\User;

class BudgetLinePolicy extends OperationsPolicy
{
    protected string $model = BudgetLine::class;

    protected function prerequisites(User $user): bool
    {
        return DomainAccess::canRead(Budget::class, $user);
    }
}
