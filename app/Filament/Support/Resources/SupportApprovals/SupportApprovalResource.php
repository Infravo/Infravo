<?php

namespace App\Filament\Support\Resources\SupportApprovals;

use App\Filament\Support\Resources\SupportApprovals\Pages\ListSupportApprovals;
use App\Filament\Support\Resources\SupportApprovals\Pages\ViewSupportApproval;
use App\Filament\Support\Resources\SupportTickets\SupportTicketResource;
use App\SupportAccess;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SupportApprovalResource extends SupportTicketResource
{
    protected static ?string $slug = 'approvals';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    public static function getModelLabel(): string
    {
        return __('Hardware approval');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Hardware approvals');
    }

    public static function canViewAny(): bool
    {
        return auth()->user() !== null && SupportAccess::isApprover(auth()->user());
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny() && SupportAccess::canReviewApproval(auth()->user(), $record);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $query = static::getModel()::query()->with(['requester', 'assignee', 'approver']);

        return auth()->user() !== null ? SupportAccess::approvalQuery($query, auth()->user()) : $query->whereRaw('1 = 0');
    }

    public static function table(Table $table): Table
    {
        $table = parent::table($table);

        return $table->columns([...$table->getColumns(), TextColumn::make('requester.name')->label(__('Requester'))->searchable()])
            ->emptyStateHeading(__('No hardware requests to approve'))
            ->emptyStateDescription(__('Hardware requests assigned to you appear here.'));
    }

    public static function getPages(): array
    {
        return ['index' => ListSupportApprovals::route('/'), 'view' => ViewSupportApproval::route('/{record}')];
    }
}
