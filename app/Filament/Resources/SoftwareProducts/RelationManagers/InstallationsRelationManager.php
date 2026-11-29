<?php

namespace App\Filament\Resources\SoftwareProducts\RelationManagers;

use App\DomainAccess;
use App\Models\Asset;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use App\Services\Advisories\AdvisoryMatcher;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class InstallationsRelationManager extends RelationManager
{
    protected static string $relationship = 'installations';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Installations');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('version')->label(__('Version'))->maxLength(120),
            Select::make('asset_id')->label(__('Device'))->searchable()->visible(fn (): bool => DomainAccess::canRead(Asset::class))
                ->getSearchResultsUsing(fn (string $search): array => Asset::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                ->getOptionLabelUsing(fn (mixed $value): ?string => Asset::find($value)?->name)
                ->rule(Rule::exists('assets', 'id')),
            Textarea::make('note')->label(__('Note'))->rows(2)->maxLength(2000)->columnSpanFull(),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('version')->defaultSort('version')->columns([
            TextColumn::make('device')->label(__('Device'))->state(fn (SoftwareInstallation $record): ?string => $record->asset?->name ?? $record->intuneDevice?->asset?->name ?? ($record->intuneDevice?->data['deviceName'] ?? null))->placeholder('—'),
            TextColumn::make('version')->label(__('Version'))->searchable()->sortable()->placeholder('—'),
            TextColumn::make('source')->label(__('Source'))->formatStateUsing(fn (string $state): string => __(SoftwareProduct::SOURCES[$state] ?? $state))->badge()->color('gray'),
            TextColumn::make('last_seen_at')->label(__('Last seen'))->dateTime()->sortable()->placeholder('—'),
        ])->modifyQueryUsing(fn ($query) => $query->with(['asset', 'intuneDevice.asset']))
            ->headerActions([
                CreateAction::make()->label(__('Add installation'))->createAnother(false)
                    ->using(function (array $data, RelationManager $livewire): Model {
                        $this->authorizeAsset($data['asset_id'] ?? null);
                        $installation = new SoftwareInstallation($data);
                        $installation->forceFill(['software_product_id' => $livewire->getOwnerRecord()->id, 'version' => trim((string) ($data['version'] ?? '')), 'source' => 'manual'])->save();

                        return $installation;
                    })->after(fn () => app(AdvisoryMatcher::class)->run()),
            ])
            ->recordActions([
                EditAction::make()->visible(fn (SoftwareInstallation $record): bool => $record->isManual())->using(function (SoftwareInstallation $record, array $data): SoftwareInstallation {
                    abort_unless($record->isManual(), 403);
                    $this->authorizeAsset($data['asset_id'] ?? null);
                    $record->fill($data)->forceFill(['version' => trim((string) ($data['version'] ?? ''))])->save();

                    return $record;
                }),
                DeleteAction::make()->visible(fn (SoftwareInstallation $record): bool => $record->isManual())->before(fn (SoftwareInstallation $record) => abort_unless($record->isManual(), 403)),
            ])
            ->emptyStateHeading(__('No installations'))->emptyStateDescription(__('Installations are imported from Intune or added here manually.'));
    }

    private function authorizeAsset(mixed $assetId): void
    {
        if (filled($assetId)) {
            Gate::authorize('view', Asset::findOrFail($assetId));
        }
    }
}
