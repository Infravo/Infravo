<?php

namespace App\Filament\Resources\Assets\RelationManagers;

use App\DomainAccess;
use App\Filament\Resources\SoftwareProducts\SoftwareProductResource;
use App\Models\IntuneDevice;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use App\Services\Advisories\AdvisoryMatcher;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class SoftwareRelationManager extends RelationManager
{
    protected static string $relationship = 'softwareInstallations';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Software');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord) && DomainAccess::canRead(SoftwareProduct::class);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        $assetId = $this->getOwnerRecord()->getKey();

        return $schema->components([
            Select::make('software_product_id')->label(__('Software'))->required()->searchable()
                ->rule(fn (Get $get, ?SoftwareInstallation $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($assetId, $get, $record): void {
                    $exists = SoftwareInstallation::query()->where('asset_id', $assetId)->where('software_product_id', $value)
                        ->where('version', trim((string) $get('version')))->when($record !== null, fn (Builder $query): Builder => $query->whereKeyNot($record->getKey()))->exists();
                    if ($exists) {
                        $fail(__('This software is already recorded for the device with this version.'));
                    }
                })
                ->disabled(fn (?SoftwareInstallation $record): bool => $record !== null)->dehydrated()
                ->getSearchResultsUsing(fn (string $search): array => SoftwareProduct::query()->where('is_ignored', false)->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                ->options(fn (): array => SoftwareProduct::query()->where('is_ignored', false)->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                ->getOptionLabelUsing(fn (mixed $value): ?string => SoftwareProduct::find($value)?->name)
                ->createOptionForm([
                    TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
                    TextInput::make('vendor')->label(__('Manufacturer'))->maxLength(255),
                ])->createOptionUsing(function (array $data): int {
                    Gate::authorize('create', SoftwareProduct::class);
                    $product = SoftwareProduct::query()->where('name_key', SoftwareProduct::keyFor($data['name']))->first() ?? new SoftwareProduct($data);
                    if (! $product->exists) {
                        $product->forceFill(['source' => 'manual'])->save();
                    }

                    return $product->getKey();
                })->createOptionModalHeading(__('Create new software')),
            TextInput::make('version')->label(__('Version'))->maxLength(120),
            Textarea::make('note')->label(__('Note'))->rows(2)->maxLength(2000)->columnSpanFull(),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        $assetId = $this->getOwnerRecord()->getKey();

        return $table->query(fn (): Builder => SoftwareInstallation::query()->with('product')->where(fn (Builder $query) => $query->where('asset_id', $assetId)
            ->orWhereIn('intune_device_id', IntuneDevice::where('asset_id', $assetId)->select('id'))))
            ->defaultSort('product.name')->columns([
                TextColumn::make('product.name')->label(__('Software'))->searchable()->sortable(),
                TextColumn::make('version')->label(__('Version'))->placeholder('—'),
                TextColumn::make('source')->label(__('Origin'))->formatStateUsing(fn (string $state): string => __(SoftwareProduct::SOURCES[$state] ?? $state))->badge()->color('gray'),
                TextColumn::make('last_seen_at')->label(__('Last seen'))->dateTime()->placeholder('—'),
            ])->recordUrl(fn (SoftwareInstallation $record): string => SoftwareProductResource::getUrl('view', ['record' => $record->software_product_id]))
            ->headerActions([
                CreateAction::make()->label(__('Add software'))->icon('heroicon-o-plus')->createAnother(false)->authorize(fn (): bool => Gate::allows('create', SoftwareInstallation::class))
                    ->modalHeading(__('Add software'))->modalSubmitActionLabel(__('Add'))->using(function (array $data) use ($assetId): Model {
                        Gate::authorize('create', SoftwareInstallation::class);
                        Gate::authorize('view', $this->getOwnerRecord());
                        $version = trim((string) ($data['version'] ?? ''));
                        $installation = new SoftwareInstallation(['version' => $version, 'note' => $data['note'] ?? null]);
                        $installation->forceFill(['software_product_id' => $data['software_product_id'], 'asset_id' => $assetId, 'source' => 'manual'])->save();

                        return $installation;
                    })->after(fn () => app(AdvisoryMatcher::class)->run()),
            ])
            ->recordActions([
                EditAction::make()->visible(fn (SoftwareInstallation $record): bool => Gate::allows('update', $record))->using(function (SoftwareInstallation $record, array $data): SoftwareInstallation {
                    Gate::authorize('update', $record);
                    $record->fill(['note' => $data['note'] ?? null])->forceFill(['version' => trim((string) ($data['version'] ?? ''))])->save();

                    return $record;
                })->after(fn () => app(AdvisoryMatcher::class)->run()),
                DeleteAction::make()->visible(fn (SoftwareInstallation $record): bool => Gate::allows('delete', $record))->before(fn (SoftwareInstallation $record) => Gate::authorize('delete', $record)),
            ])
            ->emptyStateHeading(__('No software recorded'))->emptyStateDescription(__('Software is imported from Intune or added here manually.'));
    }
}
