<?php

namespace App\Filament\Resources\Roles;

use App\Filament\FormLayout;
use App\Filament\Resources\Roles\Pages\EditRole;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Roles\RelationManagers\UsersRelationManager;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource as BaseRoleResource;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

class RoleResource extends BaseRoleResource
{
    protected static bool $shouldRegisterNavigation = false;

    public static function form(Schema $schema): Schema
    {
        return FormLayout::using($schema, fn (Schema $form): Schema => parent::form($form));
    }

    public static function table(Table $table): Table
    {
        $table = parent::table($table);

        return $table->recordActions([
            ActionGroup::make($table->getRecordActions())
                ->label(__('Actions'))->button()->color('gray'),
        ]);
    }

    public static function getRelations(): array
    {
        return [...parent::getRelations(), UsersRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            ...parent::getPages(),
            'index' => ListRoles::route('/'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }
}
