<?php

namespace App\Filament\Resources\ExternalServiceProviders\RelationManagers;

use App\DomainAccess;
use App\Filament\FormLayout;
use App\Filament\OperationsHistoryAction;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class ContactsRelationManager extends RelationManager
{
    protected static string $relationship = 'contacts';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Contact persons');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof ExternalServiceProvider && Gate::allows('view', $ownerRecord)
            && DomainAccess::canRead(ExternalServiceContact::class);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return FormLayout::compact($schema)->components([
            TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
            TextInput::make('role')->label(__('Function / role'))->maxLength(255),
            TextInput::make('email')->label(__('E-mail'))->email()->maxLength(255),
            TextInput::make('phone')->label(__('Phone'))->tel()->maxLength(50),
            TextInput::make('mobile')->label(__('Mobile number'))->tel()->maxLength(50),
            Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(10000)->columnSpanFull(),
        ])->columns(['default' => 1, 'sm' => 2]);
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Contact person'))->schema([
                TextEntry::make('name')->label(__('Name')),
                TextEntry::make('role')->label(__('Function / role'))->placeholder('—'),
            ])->columns(['default' => 1, 'sm' => 2])->columnSpanFull(),
            Section::make(__('Contact details'))->schema([
                TextEntry::make('email')->label(__('E-mail'))->placeholder('—'),
                TextEntry::make('phone')->label(__('Phone'))->placeholder('—'),
                TextEntry::make('mobile')->label(__('Mobile number'))->placeholder('—'),
            ])->columns(['default' => 1, 'md' => 2, 'xl' => 3])->columnSpanFull(),
            Section::make(__('Notes'))->schema([
                TextEntry::make('note')->label(__('Note'))->placeholder('—')->columnSpanFull(),
            ])->columns(1)->columnSpanFull(),
        ])->columns(['default' => 1, 'xl' => 2]);
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('name')->recordAction(null)->modelLabel(__('Contact person'))->pluralModelLabel(__('Contact persons'))->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable()->sortable(),
                TextColumn::make('role')->label(__('Function / role'))->searchable()->sortable()->placeholder('—'),
                TextColumn::make('email')->label(__('E-mail'))->searchable()->placeholder('—'),
                TextColumn::make('phone')->label(__('Phone'))->placeholder('—'),
                TextColumn::make('mobile')->label(__('Mobile number'))->placeholder('—'),
            ])->headerActions([
                CreateAction::make()->label(__('Create contact person'))->authorize(fn (): bool => Gate::allows('update', $this->getOwnerRecord()) && Gate::allows('create', ExternalServiceContact::class)),
            ])->recordActions([
                ActionGroup::make([
                    ViewAction::make()->schema(fn (Schema $schema): Schema => $this->infolist($schema))
                        ->extraModalFooterActions([OperationsHistoryAction::make()]),
                    EditAction::make(),
                    DeleteAction::make(),
                ])->label(__('Actions'))->button()->color('gray'),
            ])->emptyStateHeading(__('No contact persons yet'))->emptyStateDescription(__('Record the contact details of the contact persons of this company here.'));
    }
}
