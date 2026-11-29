<?php

namespace App\Filament\Resources\Suppliers\Schemas;

use App\Filament\FormLayout;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class SupplierForm
{
    public static function configure(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Supplier'))->icon('heroicon-o-building-office')->schema([
                TextInput::make('name')->label(__('Company name'))->required()->maxLength(255)->unique(ignoreRecord: true),
                TextInput::make('vat_id')->label(__('VAT ID'))->maxLength(80),
                TextInput::make('customer_number')->label(__('Our customer number'))->maxLength(120),
                TextInput::make('website')->label(__('Website'))->url()->maxLength(2048),
                Textarea::make('address')->label(__('Address'))->rows(3)->maxLength(2000)->columnSpanFull(),
            ])->columns(2)->columnSpanFull(),
            FormLayout::section(__('Contact'))->icon('heroicon-o-user')->schema([
                TextInput::make('contact_name')->label(__('Contact person'))->maxLength(255),
                TextInput::make('email')->label(__('E-mail'))->email()->maxLength(255),
                TextInput::make('phone')->label(__('Phone'))->tel()->maxLength(50),
                Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ])->columns(2)->columnSpanFull(),
        ]);
    }
}
