<?php

namespace App\Policies;

use App\Models\SoftwareProduct;

/** Licenses follow the permissions of the software (view, create, edit, delete). */
class SoftwareLicensePolicy extends OperationsPolicy
{
    protected string $model = SoftwareProduct::class;
}
