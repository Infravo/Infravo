<?php

namespace App\Filament\Resources\Budgets;

use App\DomainAccess;
use App\Eur;
use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\Resources\BudgetLines\BudgetLineResource;
use App\Filament\Resources\Budgets\Pages\CreateBudget;
use App\Filament\Resources\Budgets\Pages\EditBudget;
use App\Filament\Resources\Budgets\Pages\ListBudgets;
use App\Filament\Resources\Budgets\Pages\ViewBudget;
use App\LocalDate;
use App\Locales;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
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
use UnitEnum;

class BudgetResource extends Resource
{
    protected static ?string $model = Budget::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return __('Annual budget');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Annual budgets');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Annual budget'))->schema([
                Select::make('year')->label(__('Financial year'))->options(array_combine(range(2000, 2100), range(2000, 2100)))->searchable()
                    ->rules(['integer', 'min:2000', 'max:2100'])->dehydrateStateUsing(fn (mixed $state): ?int => filled($state) ? (int) $state : null)
                    ->default(fn (): int => LocalDate::year())->required()->unique(ignoreRecord: true),
                TextInput::make('name')->label(__('Label'))->required()->maxLength(255),
                Select::make('amount_basis')->label(__('Amount basis'))->options(Locales::labels(Budget::AMOUNT_BASES))->default('unspecified')->required()->hintAction(OperationsForms::help(__('Please set net or gross for the invoice reconciliation. The amount basis is used for all lines of this annual budget.')))->helperText(__('Existing amounts are not converted.')),
            ])->description(__('Financial year and amount basis for the associated budget lines.')),
            FormLayout::section(__('Notes'))->schema([
                Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, stats: [
            DetailLayout::stat(TextEntry::make('planned')->label(__('Plan'))->icon('heroicon-o-calculator')->state(fn (Budget $record) => Eur::format($record->plannedCents())))
                ->visible(fn () => DomainAccess::canRead(BudgetLine::class)),
            DetailLayout::stat(TextEntry::make('actual')->label(__('Actual'))->icon('heroicon-o-receipt-percent')->state(fn (Budget $record) => Eur::format($record->actualCents())))
                ->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            DetailLayout::stat(TextEntry::make('remaining')->label(__('Remaining / variance'))->icon('heroicon-o-scale')->state(fn (Budget $record) => Eur::format($record->remainingCents()))
                ->color(fn (Budget $record): string => $record->remainingCents() < 0 ? 'danger' : 'success'))
                ->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            DetailLayout::stat(TextEntry::make('expected')->label(__('Still expected'))->icon('heroicon-o-clock')->state(fn (Budget $record) => Eur::format($record->expectedCents())))
                ->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            DetailLayout::stat(TextEntry::make('forecast')->label(__('Annual forecast'))->icon('heroicon-o-chart-bar')->state(fn (Budget $record) => Eur::format($record->forecastCents()))->belowContent(__('Confirmed + recorded open costs')))
                ->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
        ], main: [
            Section::make(__('Budget lines'))->icon('heroicon-o-list-bullet')->schema([
                RepeatableEntry::make('lines')->hiddenLabel()->label(__('Budget lines'))->table([
                    TableColumn::make(__('Code')), TableColumn::make(__('Line')), TableColumn::make(__('Plan'))->alignment(Alignment::End),
                ])->schema([
                    TextEntry::make('code')->extraAttributes(['class' => 'ifv-mono']),
                    TextEntry::make('name')->url(fn (BudgetLine $record) => BudgetLineResource::getUrl('view', ['record' => $record])),
                    TextEntry::make('planned_cents')->alignEnd()->formatStateUsing(fn ($state) => Eur::format((int) $state)),
                ])->placeholder(__('No budget lines yet')),
            ])->visible(fn (): bool => DomainAccess::canRead(BudgetLine::class)),
            Section::make(__('Notes'))->icon('heroicon-o-pencil-square')->schema([
                TextEntry::make('note')->label(__('Note'))->hiddenLabel()->placeholder('—'),
            ]),
        ], aside: [
            DetailLayout::keyValues(__('Annual budget'), 'heroicon-o-calendar', [
                TextEntry::make('year')->label(__('Financial year')),
                TextEntry::make('name')->label(__('Label')),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('year')->modifyQueryUsing(fn (Builder $query): Builder => $query->withFigures())->columns([
            TextColumn::make('year')->label(__('Financial year'))->sortable()->searchable(), TextColumn::make('name')->label(__('Budget'))->searchable(),
            TextColumn::make('planned')->label(__('Plan'))->state(fn (Budget $record) => Eur::format($record->plannedCents()))->visible(fn () => DomainAccess::canRead(BudgetLine::class)),
            TextColumn::make('actual')->label(__('Actual'))->state(fn (Budget $record) => Eur::format($record->actualCents()))->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            TextColumn::make('expected')->label(__('Expected'))->state(fn (Budget $record) => Eur::format($record->expectedCents()))->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            TextColumn::make('forecast')->label(__('Forecast'))->state(fn (Budget $record) => Eur::format($record->forecastCents()))->visible(fn () => DomainAccess::canRead(BudgetExpense::class)),
            TextColumn::make('remaining')->label(__('Remaining'))->state(fn (Budget $record) => Eur::format($record->remainingCents()))->visible(fn () => DomainAccess::canRead(BudgetExpense::class))
                ->badge()->color(fn (Budget $record) => $record->remainingCents() < 0 ? 'danger' : 'success'),
        ])->filters([
            SelectFilter::make('year')->label(__('Financial year'))->options(fn () => Budget::query()->orderByDesc('year')->pluck('year', 'year')->all()),
        ])
            ->recordActions([
                ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])
                    ->label(__('Actions'))->button()->color('gray'),
            ])
            ->emptyStateHeading(__('No annual budgets yet'))->emptyStateDescription(__('Create a first entry.'));
    }

    public static function getPages(): array
    {
        return ['index' => ListBudgets::route('/'), 'create' => CreateBudget::route('/create'), 'view' => ViewBudget::route('/{record}'), 'edit' => EditBudget::route('/{record}/edit')];
    }
}
