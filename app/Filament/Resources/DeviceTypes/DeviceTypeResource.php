<?php

namespace App\Filament\Resources\DeviceTypes;

use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\Resources\DeviceTypes\Pages\ManageDeviceTypes;
use App\Models\DeviceType;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class DeviceTypeResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $model = DeviceType::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('Device type');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Device types');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount('assets');
    }

    public static function canDelete(Model $record): bool
    {
        return parent::canDelete($record) && ! $record->isInUse();
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Device type'))->columns(1)->schema([
                TextInput::make('name')->label(__('Label'))->required()->maxLength(255)->unique(ignoreRecord: true)
                    ->hintAction(OperationsForms::help(__('Used in devices, subnets and imports. Renaming keeps all existing assignments.'))),
                Select::make('icon')->label(__('Icon'))->allowHtml()->placeholder(__('Default icon'))
                    ->options(fn (): array => collect(DeviceType::ICONS)->map(fn (string $label, string $icon): string => '<span class="infravo-user-option">'
                        .svg($icon, '', ['style' => 'flex: none; width: 1.25rem; height: 1.25rem'])->toHtml().'<span>'.e(__($label)).'</span></span>')->all())
                    ->helperText(__('Shown next to the device type in the device list and on its tab.')),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Device type'))->icon(fn (DeviceType $record): string => $record->iconName())->searchable()->sortable(),
            TextColumn::make('assets_count')->label(__('Devices'))->sortable(),
        ])->recordActions([
            ActionGroup::make([EditAction::make(), DeleteAction::make()->visible(fn (DeviceType $record): bool => static::canDelete($record))])->iconButton()->hiddenLabel()->color('gray'),
        ])->emptyStateHeading(__('No device types yet'))->emptyStateDescription(__('Create device types for inventory devices and subnet assignments.'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageDeviceTypes::route('/')];
    }
}
