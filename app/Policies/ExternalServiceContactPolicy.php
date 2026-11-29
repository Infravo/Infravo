<?php

namespace App\Policies;

use App\DomainAccess;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\OperationsRecord;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class ExternalServiceContactPolicy extends OperationsPolicy
{
    protected string $model = ExternalServiceContact::class;

    protected function prerequisites(User $user): bool
    {
        return DomainAccess::canRead(ExternalServiceProvider::class, $user);
    }

    public function view(User $user, OperationsRecord $record): bool
    {
        return parent::view($user, $record) && Gate::forUser($user)->allows('view', $record->provider);
    }

    public function create(User $user): bool
    {
        return parent::create($user) && $user->can('Update:ExternalServiceProvider');
    }

    public function update(User $user, OperationsRecord $record): bool
    {
        return parent::update($user, $record) && Gate::forUser($user)->allows('update', $record->provider);
    }

    public function delete(User $user, OperationsRecord $record): bool
    {
        return parent::delete($user, $record) && Gate::forUser($user)->allows('update', $record->provider);
    }
}
