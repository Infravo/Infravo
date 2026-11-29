<?php

namespace App\Filament\Resources\Roles\RelationManagers;

use App\Filament\SupportApprovalActions;
use App\Models\Role;
use App\Models\User;
use App\SupportAccess;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

class UsersRelationManager extends RelationManager
{
    protected static string $relationship = 'users';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Existing users and manager assignment');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Role && in_array($ownerRecord->name, ['support_user', 'support_approver', 'support_agent'], true)
            && auth()->user() instanceof User && SupportAccess::canManageApprovers(auth()->user());
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('name')->columns([
            TextColumn::make('name')->label(__('Name'))->searchable(),
            TextColumn::make('email')->label(__('E-mail address'))->searchable(),
            TextColumn::make('supportApprover.name')->label(__('Approving manager'))->placeholder(__('Not assigned')),
        ])->recordActions([SupportApprovalActions::assignApprover()]);
    }

    public function render(): View
    {
        abort_unless(self::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);

        return parent::render();
    }
}
