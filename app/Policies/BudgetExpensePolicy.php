<?php

namespace App\Policies;

use App\DomainAccess;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\User;

class BudgetExpensePolicy extends OperationsPolicy
{
    protected string $model = BudgetExpense::class;

    protected function prerequisites(User $user): bool
    {
        return DomainAccess::canRead(BudgetLine::class, $user);
    }
}
