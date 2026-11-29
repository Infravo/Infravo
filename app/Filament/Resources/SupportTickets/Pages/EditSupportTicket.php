<?php

namespace App\Filament\Resources\SupportTickets\Pages;

use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Filament\SupportApprovalActions;
use App\TicketAssets;
use App\TicketSoftware;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EditSupportTicket extends EditRecord
{
    protected static string $resource = SupportTicketResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'asset_ids' => $this->getRecord()->assets()->pluck('assets.id')->all(),
            'software_ids' => $this->getRecord()->softwareProducts()->pluck('software_products.id')->all()];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return Arr::only($data, ['category', 'status', 'priority', 'assignee_id', 'asset_ids', 'software_ids']);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            DB::transaction(function () use ($record, $data): void {
                Gate::authorize('update', $record);
                $ids = array_key_exists('asset_ids', $data) ? TicketAssets::validateSelection(auth()->user(), $data['asset_ids'] ?? [], false) : null;
                $softwareIds = array_key_exists('software_ids', $data)
                    ? TicketSoftware::validateSelection(auth()->user(), $data['software_ids'] ?? [], false, $record->softwareProducts()->pluck('software_products.id')->map(fn ($id): int => (int) $id)->all()) : null;
                $record->update(Arr::except($data, ['asset_ids', 'software_ids']));
                if ($ids !== null) {
                    TicketAssets::sync($record, $ids, false);
                }
                if ($softwareIds !== null) {
                    TicketSoftware::sync($record, $softwareIds, false);
                }
            });
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => ['data.'.$field => $messages])->all());
        }

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()->color('gray')->outlined(), SupportApprovalActions::assignApprover()];
    }
}
