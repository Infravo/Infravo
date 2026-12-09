<?php

namespace App\Filament\Resources\SoftwareProducts;

use App\DomainAccess;
use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\Resources\SoftwareProducts\Pages\CreateSoftwareProduct;
use App\Filament\Resources\SoftwareProducts\Pages\EditSoftwareProduct;
use App\Filament\Resources\SoftwareProducts\Pages\ListSoftwareProducts;
use App\Filament\Resources\SoftwareProducts\Pages\ViewSoftwareProduct;
use App\Filament\Resources\SoftwareProducts\RelationManagers\AdvisoryMatchesRelationManager;
use App\Filament\Resources\SoftwareProducts\RelationManagers\InstallationsRelationManager;
use App\Filament\Resources\SoftwareProducts\RelationManagers\LicensesRelationManager;
use App\Filament\Resources\SoftwareProducts\RelationManagers\ServiceProvidersRelationManager;
use App\LicenseBalances;
use App\Locales;
use App\Models\SoftwareProduct;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class SoftwareProductResource extends Resource
{
    protected static ?string $model = SoftwareProduct::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCubeTransparent;

    protected static string|UnitEnum|null $navigationGroup = 'Software';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationLabel(): string
    {
        return __('Software');
    }

    public static function getModelLabel(): string
    {
        return __('Software');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Software');
    }

    public static function canViewAny(): bool
    {
        return DomainAccess::canRead(SoftwareProduct::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount([
            'installations',
            'advisoryMatches as open_matches_count' => fn (Builder $query) => $query->where('status', 'open'),
        ]);
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Software'))->icon('heroicon-o-cube-transparent')->schema([
                TextInput::make('name')->label(__('Designation'))->required()->maxLength(255)
                    ->disabled(fn (?SoftwareProduct $record): bool => $record?->source === 'intune')
                    ->hintAction(OperationsForms::help(__('Names from Intune cannot be changed, otherwise they would be created again at the next sync.'))),
                TextInput::make('vendor')->label(__('Manufacturer'))->maxLength(255),
                TextInput::make('required_seats')->label(__('Required seats'))->numeric()->integer()->minValue(1)->maxValue(1000000)
                    ->helperText(__('Number of license seats needed, e.g. the number of users for CALs. Leave empty to count only the installed devices.')),
                TagsInput::make('aliases')->label(__('Other names'))->columnSpanFull()
                    ->helperText(__('Alternative spellings under which the BSI lists the product, e.g. "Open Source ProFTPD".')),
                Toggle::make('is_ignored')->label(__('Do not check for vulnerabilities'))->columnSpanFull(),
                Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ])->columns(2)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Software'))->searchable()->sortable(),
            TextColumn::make('vendor')->label(__('Manufacturer'))->searchable()->sortable()->placeholder('—'),
            TextColumn::make('installations_count')->label(__('Installations'))->sortable(),
            TextColumn::make('license_balance')->label(__('Licenses'))->badge()
                ->state(function (SoftwareProduct $record): string {
                    $balance = app(LicenseBalances::class)->for($record->id);

                    return match ($balance['status'] ?? null) {
                        null => '—',
                        'short' => __(':count missing', ['count' => abs($balance['difference'])]),
                        'unused' => __(':count free', ['count' => $balance['difference']]),
                        default => $balance['seats'] === null ? __('Unlimited') : __('Matching'),
                    };
                })
                ->color(fn (SoftwareProduct $record): string => match (app(LicenseBalances::class)->for($record->id)['status'] ?? null) {
                    'short' => 'danger', 'unused' => 'warning', 'ok' => 'success', default => 'gray',
                })
                ->tooltip(__('Valid license seats compared with the installed devices or the required seats (whichever is greater).')),
            TextColumn::make('open_matches_count')->label(__('Open matches'))->sortable()->badge()->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray'),
            TextColumn::make('source')->label(__('Source'))->formatStateUsing(fn (string $state): string => __(SoftwareProduct::SOURCES[$state] ?? $state))->badge()->color('gray'),
            IconColumn::make('is_ignored')->label(__('Ignored'))->boolean()->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            SelectFilter::make('source')->label(__('Source'))->options(Locales::labels(SoftwareProduct::SOURCES)),
            TernaryFilter::make('has_open_matches')->label(__('Open matches'))->queries(
                true: fn (Builder $query) => $query->whereHas('advisoryMatches', fn (Builder $matches) => $matches->where('status', 'open')),
                false: fn (Builder $query) => $query->whereDoesntHave('advisoryMatches', fn (Builder $matches) => $matches->where('status', 'open')),
            ),
            SelectFilter::make('license_status')->label(__('License status'))->options(['short' => __('Under-licensed'), 'unused' => __('Unused licenses'), 'ok' => __('Matching')])
                ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereIn('software_products.id', app(LicenseBalances::class)->productIds($data['value'])) : $query),
            TernaryFilter::make('is_ignored')->label(__('Ignored'))->default(false),
        ])->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])->iconButton()])
            ->emptyStateHeading(__('No software yet'))->emptyStateDescription(__('Software is imported automatically from Intune or can be added manually.'));
    }

    public static function getRelations(): array
    {
        return [AdvisoryMatchesRelationManager::class, LicensesRelationManager::class, InstallationsRelationManager::class, ServiceProvidersRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSoftwareProducts::route('/'),
            'create' => CreateSoftwareProduct::route('/create'),
            'view' => ViewSoftwareProduct::route('/{record}'),
            'edit' => EditSoftwareProduct::route('/{record}/edit'),
        ];
    }
}
