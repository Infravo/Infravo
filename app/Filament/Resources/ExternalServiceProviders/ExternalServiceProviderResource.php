<?php

namespace App\Filament\Resources\ExternalServiceProviders;

use App\DomainAccess;
use App\Filament\FormLayout;
use App\Filament\Resources\ExternalServiceProviders\Pages\CreateExternalServiceProvider;
use App\Filament\Resources\ExternalServiceProviders\Pages\EditExternalServiceProvider;
use App\Filament\Resources\ExternalServiceProviders\Pages\ListExternalServiceProviders;
use App\Filament\Resources\ExternalServiceProviders\Pages\ViewExternalServiceProvider;
use App\Filament\Resources\ExternalServiceProviders\RelationManagers\ContactsRelationManager;
use App\Filament\Resources\ExternalServiceProviders\RelationManagers\SoftwareProductsRelationManager;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use UnitEnum;

class ExternalServiceProviderResource extends Resource
{
    protected static ?string $model = ExternalServiceProvider::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 4;

    public static function getModelLabel(): string
    {
        return __('External service provider');
    }

    public static function getPluralModelLabel(): string
    {
        return __('External service providers');
    }

    public static function canViewAny(): bool
    {
        return DomainAccess::canRead(ExternalServiceProvider::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->when(DomainAccess::canRead(ExternalServiceContact::class), fn (Builder $query): Builder => $query
            ->withCount('contacts')->with(['contacts' => fn (HasMany $contacts): HasMany => $contacts
            ->select(['id', 'external_service_provider_id', 'name'])->orderBy('name')]));
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Company'))->description(__('Name and specialist focus of the service provider.'))->schema([
                TextInput::make('name')->label(__('Company name'))->required()->maxLength(255),
                TextInput::make('specialty')->label(__('Service / focus'))->maxLength(255),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            FormLayout::section(__('Central contact details'))->description(__('Central contact details of the company; personal contact persons are maintained separately.'))->schema([
                TextInput::make('email')->label(__('Central e-mail'))->email()->maxLength(255),
                TextInput::make('phone')->label(__('Phone'))->tel()->maxLength(50),
                TextInput::make('website')->label(__('Website'))->url()->rules(['nullable', 'url:http,https'])->maxLength(2048)->placeholder('https://…')->columnSpanFull(),
                Textarea::make('address')->label(__('Address'))->rows(3)->maxLength(2000)->columnSpanFull(),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            FormLayout::section(__('Notes'))->description(__('Internal notes on the service provider.'))->schema([
                Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ])->collapsible()->collapsed(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Service provider'))->schema([
                TextEntry::make('name')->label(__('Company name')),
                TextEntry::make('specialty')->label(__('Service / focus'))->placeholder('—'),
            ])->columns(['default' => 1, 'sm' => 2])->columnSpanFull(),
            Section::make(__('Contact details'))->schema([
                TextEntry::make('email')->label(__('Central e-mail'))->placeholder('—'),
                TextEntry::make('phone')->label(__('Phone'))->placeholder('—'),
                TextEntry::make('website')->label(__('Website'))->placeholder('—')->url(fn (ExternalServiceProvider $record): ?string => $record->website)->openUrlInNewTab()->columnSpanFull(),
            ])->columns(['default' => 1, 'sm' => 2]),
            Section::make(__('Address'))->schema([
                TextEntry::make('address')->label(__('Address'))->placeholder('—')->columnSpanFull(),
            ])->columns(1),
            Section::make(__('Notes'))->schema([
                TextEntry::make('note')->label(__('Note'))->placeholder('—')->columnSpanFull(),
            ])->columns(1)->columnSpanFull(),
        ])->columns(['default' => 1, 'xl' => 2]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Company'))->searchable()->sortable(),
            TextColumn::make('specialty')->label(__('Service / focus'))->searchable()->sortable()->placeholder('—'),
            TextColumn::make('email')->label(__('Central e-mail'))->searchable()->placeholder('—'),
            TextColumn::make('phone')->label(__('Phone'))->searchable()->placeholder('—'),
            TextColumn::make('contacts_count')->label(__('Contacts'))->sortable()->badge()->visible(fn (): bool => DomainAccess::canRead(ExternalServiceContact::class)),
            TextColumn::make('contacts.name')->label(__('Contact persons'))->listWithLineBreaks()->limitList(2)->expandableLimitedList()->placeholder(__('No contact persons'))
                ->visible(fn (): bool => DomainAccess::canRead(ExternalServiceContact::class)),
        ])->recordActions([
            ActionGroup::make([ViewAction::make(), EditAction::make(), static::deleteAction()])->label(__('Actions'))->button()->color('gray'),
        ])->emptyStateHeading(__('No external service providers yet'))
            ->emptyStateDescription(__('Create a company. You can then manage its contact persons directly on the company.'));
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()->before(function (DeleteAction $action, ExternalServiceProvider $record): void {
            if ($record->contacts()->exists()) {
                Notification::make()->danger()->title(__('Service provider cannot be deleted'))
                    ->body(__('This service provider still has contact persons. Please remove the contacts first.'))->send();
                $action->halt();
            }
        });
    }

    public static function getRelations(): array
    {
        return [ContactsRelationManager::class, SoftwareProductsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExternalServiceProviders::route('/'),
            'create' => CreateExternalServiceProvider::route('/create'),
            'view' => ViewExternalServiceProvider::route('/{record}'),
            'edit' => EditExternalServiceProvider::route('/{record}/edit'),
        ];
    }
}
