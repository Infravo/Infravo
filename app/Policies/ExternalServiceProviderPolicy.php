<?php

namespace App\Policies;

use App\Models\ExternalServiceProvider;

class ExternalServiceProviderPolicy extends OperationsPolicy
{
    protected string $model = ExternalServiceProvider::class;
}
