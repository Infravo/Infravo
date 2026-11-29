<?php

namespace App\Filament\Resources\SoftwareProducts\RelationManagers;

use App\Eur;
use App\Filament\OperationsForms;
use App\Locales;
use App\Models\SoftwareLicense;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class LicensesRelationManager extends RelationManager
{
    protected static string $relationship = 'licenses';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Licenses');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label(__('Designation'))->required()->maxLength(255)->columnSpanFull(),
            Select::make('license_type')->label(__('License type'))->options(Locales::labels(SoftwareLicense::TYPES))->required()->default('per_device'),
            TextInput::make('quantity')->label(__('Quantity'))->numeric()->integer()->minValue(1)->maxValue(1000000)->live(onBlur: true)
                ->helperText(__('Number of units or packs bought, e.g. 3 packs.'))
                ->afterStateUpdated(fn (Get $get, Set $set) => self::updateSeats($get, $set)),
            TextInput::make('pack_size')->label(__('Seats per unit'))->numeric()->integer()->minValue(1)->maxValue(1000000)->default(1)->required()->live(onBlur: true)
                ->helperText(__('Pack size, e.g. 10 for a 10-pack.'))
                ->afterStateUpdated(fn (Get $get, Set $set) => self::updateSeats($get, $set)),
            OperationsForms::money('unit_price_eur', __('Unit price'), required: false)->helperText(__('Price per unit or pack.')),
            TextInput::make('seats')->label(__('Number of seats'))->numeric()->integer()->minValue(1)->maxValue(1000000)
                ->disabled(fn (Get $get): bool => filled($get('quantity')))->dehydrated(fn (Get $get): bool => blank($get('quantity')))
                ->helperText(fn (Get $get): string => filled($get('quantity')) ? __('Calculated as quantity × seats per unit.') : __('Leave empty for unlimited (e.g. volume or site license).')),
            OperationsForms::date('valid_until')->label(__('Valid until'))->helperText(__('Leave empty for no expiry.')),
            Select::make('supplier_id')->label(__('Supplier'))->relationship('supplier', 'name')->searchable()->preload(),
            Select::make('contract_id')->label(__('Contract'))->relationship('contract', 'name')->searchable()->preload(),
            TextInput::make('license_key')->label(__('License key'))->password()->revealable()->maxLength(2000)->autocomplete(false)
                ->helperText(__('Stored encrypted and not shown in the change log.'))->columnSpanFull(),
            Textarea::make('note')->label(__('Note'))->rows(2)->maxLength(10000)->columnSpanFull(),
        ])->columns(2);
    }

    private static function updateSeats(Get $get, Set $set): void
    {
        $quantity = (int) $get('quantity');
        if ($quantity > 0) {
            $set('seats', $quantity * max(1, (int) $get('pack_size')));
        }
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('name')->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Designation'))->searchable()->sortable(),
            TextColumn::make('license_type')->label(__('License type'))->formatStateUsing(fn (string $state): string => __(SoftwareLicense::TYPES[$state] ?? $state))->badge()->color('gray'),
            TextColumn::make('quantity')->label(__('Quantity'))->placeholder('—')->sortable()
                ->description(fn (SoftwareLicense $record): ?string => $record->quantity !== null && $record->pack_size > 1 ? __('(:count seats each)', ['count' => $record->pack_size]) : null),
            TextColumn::make('seats')->label(__('Seats'))->placeholder(__('Unlimited'))->sortable(),
            TextColumn::make('unit_price_cents')->label(__('Unit price'))->formatStateUsing(fn ($state): string => Eur::format($state))->placeholder('—')->alignEnd()->sortable(),
            TextColumn::make('total_price')->label(__('Total price'))->state(fn (SoftwareLicense $record): string => Eur::format($record->totalPriceCents()))->alignEnd(),
            TextColumn::make('valid_until')->label(__('Valid until'))->date()->placeholder(__('No expiry'))->sortable()
                ->color(fn (SoftwareLicense $record): ?string => $record->isExpired() ? 'danger' : null)
                ->description(fn (SoftwareLicense $record): ?string => $record->isExpired() ? __('Expired – no longer counted in the balance') : null),
            TextColumn::make('supplier.name')->label(__('Supplier'))->placeholder('—')->toggleable(),
            TextColumn::make('contract.name')->label(__('Contract'))->placeholder('—')->toggleable(),
        ])->headerActions([CreateAction::make()->label(__('Add license'))->createAnother(false)->using(function (array $data, RelationManager $livewire): Model {
            $license = new SoftwareLicense($data);
            $license->forceFill(['software_product_id' => $livewire->getOwnerRecord()->getKey()])->save();

            return $license;
        })])->recordActions([EditAction::make(), DeleteAction::make()])
            ->emptyStateHeading(__('No licenses yet'))->emptyStateDescription(__('Add purchased licenses to compare them with the installed devices.'));
    }
}
