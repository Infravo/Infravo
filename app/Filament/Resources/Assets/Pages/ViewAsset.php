<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\IntuneAssetActions;
use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsForms;
use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\DeviceHandovers\DeviceHandoverResource;
use App\LocalDate;
use App\Locales;
use App\Models\Asset;
use App\Models\DeviceHandover;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ViewAsset extends ViewRecord
{
    use HasPageHeader;

    protected static string $resource = AssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('primary')->size('sm'),
            IntuneAssetActions::make(),
            Action::make('createHandover')->label(__('Handover protocol'))->icon('heroicon-o-clipboard-document-check')->color('gray')->size('sm')
                ->authorize(fn (): bool => Gate::allows('create', DeviceHandover::class))
                ->modalHeading(__('Create handover protocol'))->modalDescription(__('The protocol is created with this device and can be printed afterwards.'))->modalSubmitActionLabel(__('Create protocol'))
                ->fillForm(fn (Asset $record): array => ['kind' => $record->assigned_user_id === null ? 'issue' : 'return', 'recipient_name' => $record->assignedUser?->name ?? $record->assigned_to, 'handed_over_on' => LocalDate::today()->toDateString()])
                ->schema([
                    Select::make('kind')->label(__('Type'))->options(Locales::labels(DeviceHandover::KINDS))->required(),
                    TextInput::make('recipient_name')->label(__('Name of the person'))->required()->maxLength(255),
                    OperationsForms::date('handed_over_on')->label(__('Handover date'))->required(),
                ])
                ->action(function (array $data, Asset $record) {
                    $handover = DB::transaction(function () use ($data, $record): DeviceHandover {
                        $handover = new DeviceHandover(Arr::only($data, ['kind', 'recipient_name', 'handed_over_on']));
                        $handover->forceFill(['created_by_id' => auth()->id(), 'user_id' => $record->assigned_user_id])->save();
                        $handover->syncAuthorizedAssets([$record->id]);

                        return $handover;
                    });

                    return redirect(DeviceHandoverResource::getUrl('view', ['record' => $handover]));
                }),
            ...OperationsAttachmentActions::forRecord(),
            OperationsHistoryAction::make(),
        ];
    }
}
