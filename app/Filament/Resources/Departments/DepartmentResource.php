<?php

namespace App\Filament\Resources\Departments;

use App\DocumentAccess;
use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\Resources\Departments\Pages\ManageDepartments;
use App\Models\Department;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DepartmentResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $model = Department::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('Department');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Departments');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [FormLayout::section(__('Department'))->schema([
            TextInput::make('name')->label(__('Name'))->required()->maxLength(255)->unique(ignoreRecord: true),
            TextInput::make('cost_center')->label(__('Cost center'))->required()->maxLength(120),
            OperationsForms::users('approver_id', __('Responsible approver'))
                ->options(fn (?Department $record): array => OperationsForms::userOptions(User::with('jobTitle')->orderBy('name')->get()
                    ->filter(fn (User $user): bool => DocumentAccess::canApprove($user))->pluck('name', 'id')->all(), $record?->approver_id))
                ->hintAction(OperationsForms::help(__('The person still needs an approval permission and a sufficient job title limit. Assigning them to the department grants no additional rights.'))),
            Toggle::make('active')->label(__('Active'))->default(true),
        ])]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Department'))->searchable()->sortable(),
            TextColumn::make('cost_center')->label(__('Cost center'))->searchable(),
            TextColumn::make('approver.name')->label(__('Approver'))->placeholder(__('Not assigned yet')),
            IconColumn::make('active')->label(__('Active'))->boolean(),
        ])->recordActions([ActionGroup::make([EditAction::make(), DeleteAction::make()])->iconButton()->hiddenLabel()])
            ->emptyStateHeading(__('No departments yet'))->emptyStateDescription(__('Enter the department, cost center and an authorized approver.'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageDepartments::route('/')];
    }
}
