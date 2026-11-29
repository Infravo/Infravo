<?php

namespace App\Filament\Resources\InvoiceRoutingRules;

use App\Filament\FormLayout;
use App\Filament\Resources\InvoiceRoutingRules\Pages\ManageInvoiceRoutingRules;
use App\InvoiceRouting;
use App\Models\InvoiceRoutingRule;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class InvoiceRoutingRuleResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $model = InvoiceRoutingRule::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    protected static ?string $recordTitleAttribute = 'supplier_name';

    public static function getModelLabel(): string
    {
        return __('Invoice routing rule');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Invoice routing rules');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [FormLayout::section(__('Learned assignment'))->schema([
            Text::make(fn (InvoiceRoutingRule $record): string => $record->supplier_name.' · '.__(InvoiceRouting::CONTEXTS[$record->context]).' · '.$record->source_currency)->columnSpanFull(),
            Text::make(fn (InvoiceRoutingRule $record): string => __(':target · Cost center :cost_center', ['target' => $record->department?->name ?? $record->approver?->name ?? __('Approver missing'), 'cost_center' => $record->cost_center]))->columnSpanFull(),
            Toggle::make('active')->label(__('Suggest automatically for similar invoices'))->default(true)
                ->helperText(__('A new confirmed assignment in the review dialog updates the target. Deleting removes the saved assignment.')),
        ])]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('last_confirmed_at', 'desc')->columns([
            TextColumn::make('supplier_name')->label(__('Supplier'))->searchable()->sortable(),
            TextColumn::make('context')->label(__('Service type'))->formatStateUsing(fn (string $state): string => __(InvoiceRouting::CONTEXTS[$state])),
            TextColumn::make('source_currency')->label(__('Currency')),
            TextColumn::make('department.name')->label(__('Department'))->placeholder('—'),
            TextColumn::make('approver.name')->label(__('Person'))->placeholder(__('Person responsible for the department')),
            TextColumn::make('cost_center')->label(__('Cost center')),
            TextColumn::make('confirmation_count')->label(__('Confirmations')),
            IconColumn::make('active')->label(__('Active'))->boolean(),
        ])->recordActions([ActionGroup::make([EditAction::make(), DeleteAction::make()])->iconButton()->hiddenLabel()])
            ->emptyStateHeading(__('No assignments learned yet'))->emptyStateDescription(__('Confirmed assignments from the invoice review appear here.'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageInvoiceRoutingRules::route('/')];
    }
}
