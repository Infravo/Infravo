<?php

namespace App\Filament\Resources\JobTitles;

use App\Eur;
use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Models\JobTitle;
use App\Models\User;
use App\UserAdministration;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class JobTitleResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $model = JobTitle::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('Job title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Job titles');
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
        $query = parent::getEloquentQuery()->withCount('users');

        return static::canViewAny() ? $query : $query->whereRaw('1 = 0');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Job title and approval limit'))->description(__('The net limit applies to the total of all items per order.'))->schema([
                TextInput::make('name')->label(__('Job title'))->required()->maxLength(255)->unique(ignoreRecord: true),
                OperationsForms::money('approval_limit_eur', __('Net approval limit per order'))->default('0.00')
                    ->hintAction(OperationsForms::help(__('For example 2,500.00 for a head of department. The total of all items per order is what counts.')))->helperText(__('EUR 0 means no approval authority.')),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name')->label(__('Job title')),
            TextEntry::make('approval_limit_cents')->label(__('Net approval limit per order'))->formatStateUsing(fn (int $state): string => Eur::format($state)),
            TextEntry::make('users_count')->label(__('Assigned users')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Job title'))->searchable()->sortable(),
            TextColumn::make('approval_limit_cents')->label(__('Net approval limit / order'))->formatStateUsing(fn (int $state): string => Eur::format($state))->sortable(),
            TextColumn::make('users_count')->label(__('Users'))->sortable(),
        ])->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make()])->label(__('Actions'))->button()->color('gray')]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListJobTitles::route('/'), 'create' => Pages\CreateJobTitle::route('/create'), 'view' => Pages\ViewJobTitle::route('/{record}'), 'edit' => Pages\EditJobTitle::route('/{record}/edit')];
    }
}
