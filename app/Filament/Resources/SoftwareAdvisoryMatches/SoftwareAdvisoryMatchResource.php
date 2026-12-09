<?php

namespace App\Filament\Resources\SoftwareAdvisoryMatches;

use App\DomainAccess;
use App\Filament\Resources\SoftwareAdvisoryMatches\Pages\ManageSoftwareAdvisoryMatches;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Resources\Vulnerabilities\VulnerabilityResource;
use App\Locales;
use App\Models\SecurityAdvisory;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class SoftwareAdvisoryMatchResource extends Resource
{
    protected static ?string $model = SoftwareAdvisoryMatch::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldExclamation;

    protected static string|UnitEnum|null $navigationGroup = 'Software';

    protected static ?int $navigationSort = 2;

    public static function getNavigationLabel(): string
    {
        return __('Vulnerabilities');
    }

    public static function getModelLabel(): string
    {
        return __('Vulnerability match');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Vulnerability matches');
    }

    public static function canViewAny(): bool
    {
        return DomainAccess::canRead(SoftwareProduct::class);
    }

    public static function getNavigationBadge(): ?string
    {
        $open = static::canViewAny() ? SoftwareAdvisoryMatch::where('status', 'open')->count() : 0;

        return $open > 0 ? (string) $open : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['product', 'advisory', 'vulnerability', 'reviewedBy', 'task'])->addSelect([
            'software_advisory_matches.*',
            'installation_count' => SoftwareInstallation::query()->selectRaw('count(*)')->whereColumn('software_product_id', 'software_advisory_matches.software_product_id'),
        ]);
    }

    /** Value from the match's BSI advisory or CVE, as SQL for sorting. */
    private static function sourceColumn(string $advisoryColumn, string $vulnerabilityColumn): string
    {
        return "coalesce((select {$advisoryColumn} from security_advisories where security_advisories.id = software_advisory_matches.security_advisory_id),"
            ." (select {$vulnerabilityColumn} from vulnerabilities where vulnerabilities.id = software_advisory_matches.vulnerability_id))";
    }

    public static function table(Table $table): Table
    {
        return static::matchTable($table);
    }

    /**
     * The match list; on a software product's page (forProduct) without the software column and filter and showing every
     * status instead of only the open matches.
     */
    public static function matchTable(Table $table, bool $forProduct = false): Table
    {
        return $table->defaultSort(fn (Builder $query) => $query->orderByRaw(self::sourceColumn('kev', 'kev').' desc')->orderByRaw(self::sourceColumn('published_at', 'published_at').' desc'))
            ->columns([
                TextColumn::make('classification')->label(__('Criticality'))->badge()
                    ->state(fn (SoftwareAdvisoryMatch $record): ?string => $record->classification())
                    ->formatStateUsing(fn (?string $state): string => isset(SecurityAdvisory::CLASSIFICATIONS[$state]) ? __(SecurityAdvisory::CLASSIFICATIONS[$state]) : (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        'kritisch' => 'danger', 'hoch' => 'warning', 'mittel' => 'info', default => 'gray',
                    }),
                TextColumn::make('exploitation')->label(__('Exploitation'))->badge()
                    ->state(fn (SoftwareAdvisoryMatch $record): string => $record->isExploited() ? __('Actively exploited') : ($record->epss() !== null ? Locales::number($record->epss() * 100, 1).' % EPSS' : '—'))
                    ->color(fn (SoftwareAdvisoryMatch $record): string => $record->isExploited() ? 'danger' : (($record->epss() ?? 0) >= SecurityAdvisory::EPSS_ALERT ? 'warning' : 'gray'))
                    ->tooltip(__('CISA KEV: known to be exploited. EPSS: estimated probability of exploitation in the next 30 days.')),
                TextColumn::make('product.name')->label(__('Software'))->searchable()->sortable()->visible(! $forProduct),
                TextColumn::make('reference')->label(__('Advisory'))->wrap()->extraHeaderAttributes(['style' => 'min-width: 20rem'])->extraCellAttributes(['style' => 'min-width: 20rem'])
                    ->state(fn (SoftwareAdvisoryMatch $record): string => $record->title())
                    ->description(fn (SoftwareAdvisoryMatch $record): string => $record->source() === 'cve' ? $record->reference()
                        : $record->reference().' · '.implode(', ', array_slice($record->cves(), 0, 3)).(count($record->cves()) > 3 ? ' …' : ''))
                    ->url(fn (SoftwareAdvisoryMatch $record): string => $record->source() === 'cve' ? VulnerabilityResource::getUrl('view', ['record' => $record->vulnerability_id]) : $record->url(),
                        shouldOpenInNewTab: fn (SoftwareAdvisoryMatch $record): bool => $record->source() === 'bsi')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $match) => $match
                        ->whereHas('advisory', fn (Builder $advisory) => $advisory->where('title', 'like', '%'.$search.'%')->orWhere('wid', 'like', '%'.$search.'%'))
                        ->orWhereHas('vulnerability', fn (Builder $vulnerability) => $vulnerability->where('cve_id', 'like', '%'.$search.'%')->orWhere('kev_name', 'like', '%'.$search.'%')))),
                TextColumn::make('source')->label(__('Data source'))->badge()->state(fn (SoftwareAdvisoryMatch $record): string => __(SoftwareAdvisoryMatch::SOURCES[$record->source()]))->color('gray'),
                TextColumn::make('matched_product_name')->label(__('Matched product name'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('score')->label(__('Match'))->badge()
                    ->formatStateUsing(fn (int $state): string => $state >= 100 ? __('Exact') : __('Similar (:score %)', ['score' => $state]))
                    ->color(fn (int $state): string => $state >= 100 ? 'success' : 'warning')
                    ->description(fn (SoftwareAdvisoryMatch $record): ?string => isset(SoftwareAdvisoryMatch::VERSION_STATUSES[$record->version_status]) ? __(SoftwareAdvisoryMatch::VERSION_STATUSES[$record->version_status]) : null),
                TextColumn::make('installation_count')->label(__('Inst.'))->sortable()->visible(! $forProduct),
                TextColumn::make('published_at')->label(__('Published'))->state(fn (SoftwareAdvisoryMatch $record): ?Carbon => $record->publishedAt())->dateTime()->placeholder('—')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw(self::sourceColumn('published_at', 'published_at').' '.($direction === 'asc' ? 'asc' : 'desc'))),
                TextColumn::make('task.title')->label(__('Task'))->placeholder('—')->limit(30)->toggleable(isToggledHiddenByDefault: true)
                    ->url(fn (SoftwareAdvisoryMatch $record): ?string => $record->task !== null && Gate::allows('view', $record->task) ? TaskResource::getUrl('view', ['record' => $record->task]) : null),
                TextColumn::make('status')->label(__('Status'))->badge()
                    ->formatStateUsing(fn (string $state): string => __(SoftwareAdvisoryMatch::STATUSES[$state] ?? $state))
                    ->color(fn (string $state): string => match ($state) {
                        'open' => 'danger', 'affected' => 'warning', 'resolved' => 'success', default => 'gray',
                    }),
            ])->filters([
                SelectFilter::make('status')->label(__('Status'))->options(Locales::labels(SoftwareAdvisoryMatch::STATUSES))->default($forProduct ? null : 'open'),
                SelectFilter::make('source')->label(__('Data source'))->options(Locales::labels(SoftwareAdvisoryMatch::SOURCES))
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'bsi' => $query->whereNotNull('security_advisory_id'), 'cve' => $query->whereNotNull('vulnerability_id'), default => $query,
                    }),
                SelectFilter::make('classification')->label(__('Criticality'))->options(Locales::labels(SecurityAdvisory::CLASSIFICATIONS))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where(fn (Builder $match) => $match->whereHas('advisory', fn (Builder $advisory) => $advisory->where('classification', $data['value']))
                            ->orWhereHas('vulnerability', fn (Builder $vulnerability) => VulnerabilityResource::whereClassification($vulnerability, $data['value']))) : $query),
                TernaryFilter::make('kev')->label(__('Actively exploited (KEV)'))->queries(
                    true: fn (Builder $query) => $query->where(fn (Builder $match) => $match->whereHas('advisory', fn (Builder $advisory) => $advisory->where('kev', true))
                        ->orWhereHas('vulnerability', fn (Builder $vulnerability) => $vulnerability->where('kev', true))),
                    false: fn (Builder $query) => $query->whereDoesntHave('advisory', fn (Builder $advisory) => $advisory->where('kev', true))
                        ->whereDoesntHave('vulnerability', fn (Builder $vulnerability) => $vulnerability->where('kev', true)),
                ),
                SelectFilter::make('software_product_id')->label(__('Software'))->relationship('product', 'name')->searchable()->preload()->visible(! $forProduct),
            ])->recordActions([
                Action::make('review')->label(__('Review'))->icon('heroicon-o-clipboard-document-check')->color('gray')
                    ->authorize('update')->modalHeading(__('Review match'))
                    ->modalDescription(fn (SoftwareAdvisoryMatch $record): string => $record->version_status === 'affected'
                        ? __('According to the vendor, an installed version is in the affected range.')
                        : __('The match is based on the product name. Please check whether the installed version is affected.'))
                    ->fillForm(fn (SoftwareAdvisoryMatch $record): array => ['status' => $record->status, 'note' => $record->note])
                    ->schema([
                        Select::make('status')->label(__('Status'))->options(Locales::labels(SoftwareAdvisoryMatch::STATUSES))->required(),
                        Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(2000),
                    ])
                    ->action(function (SoftwareAdvisoryMatch $record, array $data): void {
                        DB::transaction(function () use ($record, $data): void {
                            $match = SoftwareAdvisoryMatch::whereKey($record->id)->lockForUpdate()->firstOrFail();
                            $match->forceFill(['status' => $data['status'], 'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
                                'reviewed_by_id' => auth()->id(), 'reviewed_at' => now()])->save();
                            activity('software_products')->performedOn($record->product)->causedBy(auth()->user())->event('updated')
                                ->withProperties(['advisory' => $record->reference(), 'status' => $data['status']])->log('Vulnerability match reviewed');
                        });
                    }),
            ])->emptyStateHeading(__('No matches'))->emptyStateDescription(__('New BSI advisories and CVEs are matched automatically against the software in use.'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageSoftwareAdvisoryMatches::route('/')];
    }
}
