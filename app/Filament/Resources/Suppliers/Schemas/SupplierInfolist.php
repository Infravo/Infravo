<?php

namespace App\Filament\Resources\Suppliers\Schemas;

use App\Filament\DetailLayout;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class SupplierInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Section::make(__('Company'))->icon('heroicon-o-building-office')->schema([
                TextEntry::make('name')->label(__('Company name')),
                TextEntry::make('vat_id')->label(__('VAT ID'))->placeholder('—'),
                TextEntry::make('customer_number')->label(__('Our customer number'))->placeholder('—'),
                TextEntry::make('website')->label(__('Website'))->placeholder('—'),
                TextEntry::make('address')->label(__('Address'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('note')->label(__('Note'))->placeholder('—')->columnSpanFull(),
            ])->columns(2),
        ], aside: [DetailLayout::keyValues(__('Contact'), 'heroicon-o-user', [
            TextEntry::make('contact_name')->label(__('Contact person'))->placeholder('—'),
            TextEntry::make('email')->label(__('E-mail'))->placeholder('—'),
            TextEntry::make('phone')->label(__('Phone'))->placeholder('—'),
        ])]);
    }
}
