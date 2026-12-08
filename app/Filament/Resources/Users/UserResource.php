<?php

namespace App\Filament\Resources\Users;

use App\Eur;
use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\Resources\Users\RelationManagers\AssetsRelationManager;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use App\SupportAccess;
use App\UserAdministration;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Password;
use UnitEnum;

class UserResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $recordTitleAttribute = 'name';

    /** @return list<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'email'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([__('E-mail') => $record->email]);
    }

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return __('User');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Users');
    }

    public static function canViewAny(): bool
    {
        return auth()->user() instanceof User && UserAdministration::canManage(auth()->user());
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['roles', 'jobTitle', 'supportApprover', 'ssoIdentities']);

        return static::canViewAny() ? $query : $query->whereRaw('1 = 0');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('User account'))->schema([
                TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
                TextInput::make('email')->label(__('E-mail address'))->email()->required()->maxLength(255)->unique(ignoreRecord: true),
                Toggle::make('is_service_account')->label(__('Service account'))->default(false)->columnSpanFull()
                    ->helperText(__('For integrations such as the API or a scanner, not a person. Service accounts do not appear in people lists such as assigned employee, responsible person or approver. Sign-in and roles are unaffected.')),
            ]),
            FormLayout::section(__('Password'))->schema([
                TextInput::make('password')->label(__('Password'))->password()->revealable()->autocomplete('new-password')
                    ->required(fn (string $operation): bool => $operation === 'create')->rules(['nullable', Password::default()])
                    ->maxLength(255)->dehydrated(fn (?string $state): bool => filled($state))
                    ->helperText(__('At least 12 characters. Leave empty when editing to keep the password.')),
            ])->columns(1)->collapsed(fn (string $operation): bool => $operation === 'edit'),
        ], aside: [
            FormLayout::section(__('Access and approvals'))->description(__('Roles control access. The job title limit applies net to each whole order; EUR 0 grants no approval authority.'))
                ->schema([
                    Select::make('role_ids')->label(__('Roles'))->multiple()->options(fn (): array => Role::where('guard_name', 'web')->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()->preload()->disabled(fn (?User $record): bool => $record?->id === auth()->id())
                        ->helperText(__('Without a role, the user cannot sign in. The support portal needs e.g. support_user, the IT app e.g. panel_user.')),
                    Select::make('job_title_id')->label(__('Job title'))->options(fn (): array => JobTitle::orderBy('name')->get()->mapWithKeys(fn (JobTitle $title): array => [$title->id => __(':title · :limit net', ['title' => $title->name, 'limit' => Eur::format($title->approval_limit_cents)])])->all())
                        ->searchable()->preload()->placeholder(__('Not assigned'))->disabled(fn (?User $record): bool => $record?->id === auth()->id()),
                    OperationsForms::users('support_approver_id', __('Approving manager'))->options(function (?User $record): array {
                        $options = SupportAccess::approverOptions($record);
                        $current = $record?->supportApprover;
                        if ($current !== null && $current->id === auth()->id() && SupportAccess::isApprover($current)) {
                            $options[$current->id] = $current->name;
                        }

                        return OperationsForms::userOptions($options, $record?->support_approver_id);
                    })
                        ->searchable()->preload()->placeholder(__('Not assigned'))->disabled(fn (?User $record): bool => $record?->id === auth()->id()),
                ])->columns(1)->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('User'))->schema([
                TextEntry::make('name')->label(__('Name')), TextEntry::make('email')->label(__('E-mail address')),
                TextEntry::make('is_service_account')->label(__('Account type'))->badge()->color(fn (bool $state): string => $state ? 'gray' : 'primary')
                    ->formatStateUsing(fn (bool $state): string => $state ? __('Service account') : __('Person')),
                TextEntry::make('roles.name')->label(__('Roles'))->badge()->placeholder(__('No roles')),
                TextEntry::make('jobTitle.name')->label(__('Job title'))->placeholder(__('Not assigned')),
                TextEntry::make('jobTitle.approval_limit_cents')->label(__('Net approval limit per order'))->formatStateUsing(fn (int $state): string => Eur::format($state))->placeholder(__('No approval authority')),
                TextEntry::make('supportApprover.name')->label(__('Approving manager'))->placeholder(__('Not assigned')),
            ])->columns(2)->columnSpanFull(),
            Section::make(__('SSO links'))->schema([
                RepeatableEntry::make('ssoIdentities')->hiddenLabel()->schema([
                    TextEntry::make('provider')->label(__('Provider')), TextEntry::make('issuer')->label(__('Tenant / issuer')),
                    TextEntry::make('provider_id')->label(__('Immutable external user ID')),
                ])->columns(3)->placeholder(__('No link')),
            ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Name / e-mail'))->description(fn (User $record): string => $record->email)->searchable(['name', 'email'])->sortable(),
            TextColumn::make('is_service_account')->label(__('Account type'))->badge()->color('gray')
                ->formatStateUsing(fn (bool $state): ?string => $state ? __('Service account') : null),
            TextColumn::make('roles.name')->label(__('Roles'))->badge()->listWithLineBreaks(),
            TextColumn::make('jobTitle.name')->label(__('Job title'))->placeholder(__('Not assigned')),
            TextColumn::make('jobTitle.approval_limit_cents')->label(__('Net limit / order'))->formatStateUsing(fn (int $state): string => Eur::format($state))->placeholder('—'),
            TextColumn::make('supportApprover.name')->label(__('Manager'))->placeholder(__('Not assigned')),
        ])->filters([
            TernaryFilter::make('is_service_account')->label(__('Account type'))->placeholder(__('All'))
                ->trueLabel(__('Service accounts'))->falseLabel(__('People')),
        ])->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make()])->label(__('Actions'))->button()->color('gray')]);
    }

    public static function getRelations(): array
    {
        return [
            AssetsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListUsers::route('/'), 'create' => Pages\CreateUser::route('/create'), 'view' => Pages\ViewUser::route('/{record}'), 'edit' => Pages\EditUser::route('/{record}/edit')];
    }
}
