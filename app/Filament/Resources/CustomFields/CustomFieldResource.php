<?php

namespace App\Filament\Resources\CustomFields;

use App\Filament\FormLayout;
use App\Filament\Resources\CustomFields\Pages\CreateCustomField;
use App\Filament\Resources\CustomFields\Pages\EditCustomField;
use App\Filament\Resources\CustomFields\Pages\ListCustomFields;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Spiggle\DynamicFields\Filament\Resources\CustomFields\CustomFieldResource as BaseCustomFieldResource;

class CustomFieldResource extends BaseCustomFieldResource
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

    public static function getNavigationLabel(): string
    {
        return __('Custom fields');
    }

    public static function getModelLabel(): string
    {
        return __('Custom field');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Custom fields');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomFields::route('/'),
            'create' => CreateCustomField::route('/create'),
            'edit' => EditCustomField::route('/{record}/edit'),
        ];
    }

    protected static function userCanManageCustomFields(): bool
    {
        return Filament::auth()->user()?->hasRole('super_admin') ?? false;
    }
}
