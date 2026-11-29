<?php

namespace App\Filament\Support\Resources\ProcurementRequests;

use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource as BaseResource;
use App\ProcurementAccess;
use App\ProcurementApproval;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ProcurementRequestResource extends BaseResource
{
    protected static string|UnitEnum|null $navigationGroup = null;

    protected static ?int $navigationSort = 10;

    public static function canViewAny(): bool
    {
        return auth()->user() !== null && (ProcurementAccess::canRequestInSupport(auth()->user()) || ProcurementApproval::hasRole(auth()->user()));
    }

    public static function canCreate(): bool
    {
        return auth()->user() !== null && ProcurementAccess::canRequestInSupport(auth()->user());
    }

    public static function getEloquentQuery(): Builder
    {
        return ProcurementAccess::query(static::getModel()::query()->with(['requester', 'budgetLine', 'items.budgetLine.budget', 'supportTicket', 'approver.jobTitle']), auth()->user());
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListProcurementRequests::route('/'), 'create' => Pages\CreateProcurementRequest::route('/create'), 'view' => Pages\ViewProcurementRequest::route('/{record}'), 'edit' => Pages\EditProcurementRequest::route('/{record}/edit')];
    }
}
