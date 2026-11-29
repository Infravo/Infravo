<?php

namespace App;

use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\CalendarEvent;
use App\Models\Contract;
use App\Models\DeviceHandover;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\SoftwareProduct;
use App\Models\Supplier;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

final class DomainAccess
{
    public const array MODELS = [Asset::class, Contract::class, Budget::class, BudgetLine::class, BudgetExpense::class, Task::class, ExternalServiceProvider::class, ExternalServiceContact::class, Supplier::class, SoftwareProduct::class, DeviceHandover::class, CalendarEvent::class];

    public static function canRead(string $model, ?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && Gate::forUser($user)->allows('viewAny', $model)
            && $user->can('View:'.class_basename($model));
    }
}
