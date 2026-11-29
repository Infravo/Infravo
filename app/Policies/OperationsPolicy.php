<?php

namespace App\Policies;

use App\Models\OperationsRecord;
use App\Models\User;
use Filament\Facades\Filament;

abstract class OperationsPolicy
{
    protected string $model;

    protected function prerequisites(User $user): bool
    {
        return true;
    }

    protected function allowed(User $user, string $action): bool
    {
        return $user->canAccessPanel(Filament::getPanel('infravo')) && $this->prerequisites($user)
            && $user->can($action.':'.class_basename($this->model));
    }

    public function viewAny(User $user): bool
    {
        return $this->allowed($user, 'ViewAny');
    }

    public function view(User $user, OperationsRecord $record): bool
    {
        return $this->viewAny($user) && $this->allowed($user, 'View');
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $this->allowed($user, 'View') && $this->allowed($user, 'Create');
    }

    public function update(User $user, OperationsRecord $record): bool
    {
        return $this->view($user, $record) && $this->allowed($user, 'Update');
    }

    public function delete(User $user, OperationsRecord $record): bool
    {
        return $this->view($user, $record) && $this->allowed($user, 'Delete');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function import(User $user): bool
    {
        return $this->viewAny($user) && $this->allowed($user, 'View') && $this->create($user)
            && $this->allowed($user, 'Update') && $this->allowed($user, 'Import');
    }

    public function uploadAttachment(User $user, OperationsRecord $record): bool
    {
        return $this->update($user, $record) && $this->allowed($user, 'UploadAttachment');
    }

    public function deleteAttachment(User $user, OperationsRecord $record): bool
    {
        return $this->update($user, $record) && $this->allowed($user, 'DeleteAttachment');
    }
}
