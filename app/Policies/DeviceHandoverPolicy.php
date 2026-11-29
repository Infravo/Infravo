<?php

namespace App\Policies;

use App\Models\DeviceHandover;
use App\Models\OperationsRecord;
use App\Models\User;

class DeviceHandoverPolicy extends OperationsPolicy
{
    protected string $model = DeviceHandover::class;

    public function update(User $user, OperationsRecord $record): bool
    {
        return ! $record->isSigned() && parent::update($user, $record);
    }

    public function delete(User $user, OperationsRecord $record): bool
    {
        return ! $record->isSigned() && parent::delete($user, $record);
    }

    public function deleteAttachment(User $user, OperationsRecord $record): bool
    {
        return false;
    }
}
