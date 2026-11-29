<?php

namespace App\Filament\Resources\BudgetLines;

use App\DomainAccess;
use App\Eur;
use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\Resources\BudgetExpenses\BudgetExpenseResource;
use App\Filament\Resources\BudgetLines\Pages\CreateBudgetLine;
use App\Filament\Resources\BudgetLines\Pages\EditBudgetLine;
use App\Filament\Resources\BudgetLines\Pages\ListBudgetLines;
use App\Filament\Resources\BudgetLines\Pages\ViewBudgetLine;
use App\Filament\Resources\Contracts\ContractResource;
use App\Locales;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use Asignua\FilamentSpreadsheetGrid\Columns\GridColumn;
use Asignua\FilamentSpreadsheetGrid\SpreadsheetGrid;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class BudgetLineResource extends Resource
{
    protected static ?string $model = BudgetLine::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('Budget line');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Budget lines');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Budget line'))->schema([
                OperationsForms::related('budget_id', __('Annual budget'), 'budget', Budget::class)->required()->default(fn () => request()->integer('budget_id') ?: null),
                TextInput::make('code')->label(__('Line code'))->required()->maxLength(80),
                TextInput::make('name')->label(__('Label'))->required()->maxLength(255),
                Select::make('category')->label(__('Cost category'))->options(Locales::labels(BudgetLine::CATEGORIES))->required()->default('other'),
                OperationsForms::money('planned_eur', __('Planned amount'))->default('0.00'),
                OperationsForms::related('contract_id', __('Contract (optional)'), 'contract', Contract::class)
                    ->hintAction(OperationsForms::help(__('One budget line is possible per contract and year. The planned amount is deliberately set manually.'))),
            ]),
            FormLayout::section(__('Notes'))->schema([
                Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ])->collapsible()->collapsed(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, stats: [
            DetailLayout::stat(TextEntry::make('planned_cents')->label(__('Planned amount'))->icon('heroicon-o-calculator')->formatStateUsing(fn ($state) => Eur::format((int) $state))),
            DetailLayout::stat(TextEntry::make('actual')->label(__('Actual'))->icon('heroicon-o-receipt-percent')->state(fn (BudgetLine $record) => Eur::format($record->actualCents())))
                ->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            DetailLayout::stat(TextEntry::make('remaining')->label(__('Remaining / variance'))->icon('heroicon-o-scale')->state(fn (BudgetLine $record) => Eur::format($record->remainingCents()))
                ->color(fn (BudgetLine $record): string => $record->remainingCents() < 0 ? 'danger' : 'success'))
                ->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            DetailLayout::stat(TextEntry::make('expected')->label(__('Still expected'))->icon('heroicon-o-clock')->state(fn (BudgetLine $record) => Eur::format($record->expectedCents())))
                ->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            DetailLayout::stat(TextEntry::make('forecast')->label(__('Annual forecast'))->icon('heroicon-o-chart-bar')->state(fn (BudgetLine $record) => Eur::format($record->forecastCents()))->belowContent(__('Confirmed + recorded open costs')))
                ->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
        ], main: [
            Section::make(__('Actual expenses'))->icon('heroicon-o-receipt-percent')->schema([
                RepeatableEntry::make('expenses')->hiddenLabel()->label(__('Actual expenses'))->table([
                    TableColumn::make(__('Date')), TableColumn::make(__('Expense')), TableColumn::make(__('Amount'))->alignment(Alignment::End), TableColumn::make(__('Status')),
                ])->schema([
                    TextEntry::make('spent_on')->date(),
                    TextEntry::make('name')->url(fn (BudgetExpense $record) => BudgetExpenseResource::getUrl('view', ['record' => $record])),
                    TextEntry::make('amount_cents')->alignEnd()->formatStateUsing(fn ($state) => Eur::format((int) $state)),
                    TextEntry::make('status')->formatStateUsing(fn ($state): string => __(BudgetExpense::STATUSES[$state]))->badge(),
                ])->placeholder(__('No actual expenses yet')),
            ])->visible(fn (): bool => DomainAccess::canRead(BudgetExpense::class)),
            Section::make(__('Notes'))->icon('heroicon-o-pencil-square')->schema([
                TextEntry::make('note')->label(__('Note'))->hiddenLabel()->placeholder('—'),
            ]),
        ], aside: [
            DetailLayout::keyValues(__('Budget line'), 'heroicon-o-tag', [
                TextEntry::make('budget.year')->label(__('Financial year')),
                TextEntry::make('code')->label(__('Line code'))->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('name')->label(__('Label')),
                TextEntry::make('category')->label(__('Cost category'))->formatStateUsing(fn ($state): string => __(BudgetLine::CATEGORIES[$state])),
            ]),
            DetailLayout::keyValues(__('Contract assignment'), 'heroicon-o-document-text', [
                TextEntry::make('contract.name')->label(__('Contract'))->placeholder('—')
                    ->url(fn (BudgetLine $record) => $record->contract ? ContractResource::getUrl('view', ['record' => $record->contract]) : null),
                TextEntry::make('contract_plan')->label(__('Forecast this year'))
                    ->state(fn (BudgetLine $record) => $record->contract ? Eur::format($record->contract->plannedCostForYear($record->budget->year)) : '—')
                    ->hintIcon('heroicon-o-information-circle', __('Full intervals from the contract start within the year and the recorded term. The manual planned amount and the actual expenses remain independent.')),
            ])->visible(fn (): bool => DomainAccess::canRead(Contract::class)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('code')->modifyQueryUsing(fn (Builder $query): Builder => $query->withFigures())->header(SpreadsheetGrid::toolbar())->recordUrl(fn ($record, $livewire) => $livewire->isSpreadsheetGridActive() ? null : (Gate::allows('view', $record) ? static::getUrl('view', ['record' => $record]) : null))->columns([
            TextColumn::make('budget.year')->label(__('Year'))->sortable(), TextColumn::make('code')->label(__('Code'))->searchable(),
            GridColumn::make('name')->label(__('Line'))->required()->maxLength(255)->searchable(),
            GridColumn::make('category')->label(__('Category'))->select(Locales::labels(BudgetLine::CATEGORIES))->required(),
            GridColumn::make('planned_eur')->label(__('Plan (EUR)'))->required()->rules(['regex:'.Eur::INPUT_PATTERN]),
            TextColumn::make('actual')->label(__('Actual'))->state(fn (BudgetLine $record) => Eur::format($record->actualCents()))->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            TextColumn::make('expected')->label(__('Expected'))->state(fn (BudgetLine $record) => Eur::format($record->expectedCents()))->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            TextColumn::make('forecast')->label(__('Forecast'))->state(fn (BudgetLine $record) => Eur::format($record->forecastCents()))->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            TextColumn::make('remaining')->label(__('Remaining'))->state(fn (BudgetLine $record) => Eur::format($record->remainingCents()))->visible(fn () => DomainAccess::canRead(BudgetExpense::class))->badge()->color(fn (BudgetLine $record) => $record->remainingCents() < 0 ? 'danger' : 'success'),
        ])->filters([
            SelectFilter::make('budget_id')->label(__('Annual budget'))->relationship('budget', 'year'), SelectFilter::make('category')->label(__('Category'))->options(Locales::labels(BudgetLine::CATEGORIES)),
        ])
            ->recordActions([
                ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])
                    ->label(__('Actions'))->button()->color('gray'),
            ])
            ->emptyStateHeading(__('No budget lines yet'))->emptyStateDescription(__('Create a first entry.'));
    }

    public static function getPages(): array
    {
        return ['index' => ListBudgetLines::route('/'), 'create' => CreateBudgetLine::route('/create'), 'view' => ViewBudgetLine::route('/{record}'), 'edit' => EditBudgetLine::route('/{record}/edit')];
    }
}
