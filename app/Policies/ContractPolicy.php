<?php

namespace App\Policies;

use App\Models\Contract;

class ContractPolicy extends OperationsPolicy
{
    protected string $model = Contract::class;
}
