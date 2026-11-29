<?php

namespace App\Filament\Resources\Secrets;

use App\Filament\FormLayout;
use App\Filament\Resources\Secrets\Pages\ManageSecrets;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Packstub\Flow\Filament\Resources\SecretResource as BaseSecretResource;

class SecretResource extends BaseSecretResource
{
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

    public static function getPages(): array
    {
        return [
            'index' => ManageSecrets::route('/'),
        ];
    }
}
