<?php

namespace App\Filament\Resources\Suppliers\Tables;

use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SuppliersTable
{
    public static function configure(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Company'))->searchable()->sortable(),
            TextColumn::make('contact_name')->label(__('Contact person'))->searchable()->placeholder('—'),
            TextColumn::make('email')->label(__('E-mail'))->searchable()->placeholder('—'),
            TextColumn::make('phone')->label(__('Phone'))->placeholder('—'),
            TextColumn::make('customer_number')->label(__('Customer number'))->searchable()->placeholder('—'),
            TextColumn::make('vat_id')->label(__('VAT no.'))->searchable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
        ])->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])->iconButton()])
            ->emptyStateHeading(__('No suppliers yet'))->emptyStateDescription(__('Create suppliers centrally and link them to documents, contracts, procurements and devices.'));
    }
}
