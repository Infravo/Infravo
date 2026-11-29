<?php

namespace App\Filament\Resources\BudgetExpenses;

use App\Eur;
use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsForms;
use App\Filament\Resources\BudgetExpenses\Pages\CreateBudgetExpense;
use App\Filament\Resources\BudgetExpenses\Pages\EditBudgetExpense;
use App\Filament\Resources\BudgetExpenses\Pages\ListBudgetExpenses;
use App\Filament\Resources\BudgetExpenses\Pages\ViewBudgetExpense;
use App\Filament\Resources\BudgetLines\BudgetLineResource;
use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use App\LocalDate;
use App\Locales;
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
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class BudgetExpenseResource extends Resource
{
    protected static ?string $model = BudgetExpense::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 3;

    public static function getModelLabel(): string
    {
        return __('Actual expense');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Actual expenses');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Expense'))->schema([
                TextInput::make('name')->label(__('Label'))->required()->maxLength(255),
                OperationsForms::related('budget_line_id', __('Budget line'), 'line', BudgetLine::class)->required()->default(fn () => request()->integer('budget_line_id') ?: null)->disabled(fn (?BudgetExpense $record): bool => $record?->document_approval_id !== null)
                    ->getOptionLabelFromRecordUsing(fn (BudgetLine $record) => $record->budget->year.' · '.$record->code.' · '.$record->name),
                OperationsForms::date('spent_on')->label(__('Expense date'))->disabled(fn (?BudgetExpense $record): bool => $record?->document_approval_id !== null)->required()->default(fn () => LocalDate::today())->helperText(__('Must be within the financial year of the selected budget line.')),
                OperationsForms::money('amount_eur', __('Actual amount'))->disabled(fn (?BudgetExpense $record): bool => $record?->document_approval_id !== null),
                TextInput::make('reference')->label(__('Receipt / invoice reference'))->maxLength(255),
            ]),
            FormLayout::section(__('Comment'))->schema([
                Textarea::make('note')->label(__('Comment'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ]),
        ], aside: [
            FormLayout::section(__('Booking'))->schema([
                Select::make('kind')->disabled(fn (?BudgetExpense $record): bool => $record?->document_approval_id !== null)->label(__('Booking type'))->options(['expense' => __('Expense'), 'credit' => __('Credit note')])->default('expense')->required(),
                Select::make('status')->disabled(fn (?BudgetExpense $record): bool => $record?->document_approval_id !== null)->label(__('Status'))->options(Locales::labels(BudgetExpense::STATUSES))->default('confirmed')->required()->helperText(__('Only confirmed amounts count towards actual spending. Confirmation is not proof of payment.')),
                OperationsForms::date('due_on')->label(__('Payment due')),
                OperationsForms::date('paid_on')->label(__('Actually paid on')),
            ])->columns(1),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Section::make(__('Documents'))->icon('heroicon-o-paper-clip')->schema([
                OperationsAttachmentActions::entry(),
            ]),
            Section::make(__('Comment'))->icon('heroicon-o-pencil-square')->schema([
                TextEntry::make('note')->label(__('Comment'))->hiddenLabel()->placeholder('—'),
            ]),
        ], aside: [
            DetailLayout::keyValues(__('Reconciliation'), 'heroicon-o-check-circle', [
                TextEntry::make('kind')->label(__('Type'))->formatStateUsing(fn (string $state): string => $state === 'credit' ? __('Credit note') : __('Expense')),
                TextEntry::make('document.number')->label(__('Invoice approval'))->placeholder('—')->url(fn (BudgetExpense $record): ?string => $record->document !== null && Gate::allows('view', $record->document) ? DocumentApprovalResource::getUrl('view', ['record' => $record->document]) : null),
                TextEntry::make('status')->label(__('Status'))->formatStateUsing(fn ($state): string => __(BudgetExpense::STATUSES[$state]))->badge(),
                TextEntry::make('due_on')->label(__('Due on'))->date()->placeholder('—'),
                TextEntry::make('paid_on')->label(__('Paid on'))->date()->placeholder(__('No proof of payment yet')),
                TextEntry::make('charge.contract.name')->label(__('Contract'))->placeholder(__('Manual expense')),
                TextEntry::make('charge.period_start')->label(__('Service period from'))->date()->placeholder('—'),
            ]),
            DetailLayout::keyValues(__('Expense'), 'heroicon-o-receipt-percent', [
                TextEntry::make('name')->label(__('Expense')),
                TextEntry::make('amount_cents')->label(__('Actual amount'))->weight(FontWeight::SemiBold)->formatStateUsing(fn ($state) => Eur::format((int) $state)),
                TextEntry::make('spent_on')->label(__('Expense date'))->date(),
                TextEntry::make('reference')->label(__('Receipt / invoice'))->placeholder('—'),
            ]),
            DetailLayout::keyValues(__('Budget assignment'), 'heroicon-o-tag', [
                TextEntry::make('line.budget.year')->label(__('Financial year')),
                TextEntry::make('line.name')->label(__('Budget line'))
                    ->url(fn (BudgetExpense $record) => BudgetLineResource::getUrl('view', ['record' => $record->line])),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('spent_on')->columns([
            TextColumn::make('spent_on')->label(__('Date'))->date()->sortable(), TextColumn::make('name')->label(__('Expense'))->searchable(),
            TextColumn::make('line.budget.year')->label(__('Year'))->sortable(), TextColumn::make('line.name')->label(__('Line'))->searchable(),
            TextColumn::make('amount_cents')->label(__('Actual amount'))->formatStateUsing(fn ($state, BudgetExpense $record) => Eur::format(($record->kind === 'credit' ? -1 : 1) * (int) $state))->sortable(),
            TextColumn::make('status')->label(__('Status'))->formatStateUsing(fn ($state): string => __(BudgetExpense::STATUSES[$state]))->badge()->color(fn ($state): string => match ($state) {
                'expected' => 'warning', 'confirmed' => 'success', default => 'gray'
            }),
            TextColumn::make('due_on')->label(__('Due'))->date()->sortable(),
            TextColumn::make('charge.contract.name')->label(__('Contract'))->placeholder(__('Manual'))->toggleable(),
            TextColumn::make('reference')->label(__('Receipt reference'))->searchable()->toggleable(),
        ])->filters([
            SelectFilter::make('status')->label(__('Status'))->options(Locales::labels(BudgetExpense::STATUSES)),
            SelectFilter::make('budget_line_id')->label(__('Line'))->relationship('line', 'name')->searchable(),
        ])
            ->recordActions([
                ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])
                    ->label(__('Actions'))->button()->color('gray'),
            ])
            ->emptyStateHeading(__('No actual expenses yet'))->emptyStateDescription(__('Create a first entry.'));
    }

    public static function getPages(): array
    {
        return ['index' => ListBudgetExpenses::route('/'), 'create' => CreateBudgetExpense::route('/create'), 'view' => ViewBudgetExpense::route('/{record}'), 'edit' => EditBudgetExpense::route('/{record}/edit')];
    }
}
