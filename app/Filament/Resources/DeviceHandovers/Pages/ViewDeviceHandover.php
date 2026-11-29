<?php

namespace App\Filament\Resources\DeviceHandovers\Pages;

use App\DomainAttachments;
use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\DeviceHandovers\DeviceHandoverResource;
use App\Models\DeviceHandover;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ViewDeviceHandover extends ViewRecord
{
    protected static string $resource = DeviceHandoverResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pdf')->label(__('PDF for printing'))->icon('heroicon-o-printer')->color('gray')->size('sm')
                ->url(fn (DeviceHandover $record): string => route('infravo.handovers.pdf', $record), shouldOpenInNewTab: true),
            Action::make('uploadSigned')->label(__('Upload signed protocol'))->icon('heroicon-o-arrow-up-tray')->size('sm')
                ->authorize(fn (DeviceHandover $record): bool => Gate::allows('uploadAttachment', $record))
                ->schema([FileUpload::make('file')->label(__('Scan'))->storeFiles(false)->acceptedFileTypes(['application/pdf', 'image/png', 'image/jpeg'])->maxSize(10240)->required()
                    ->helperText(__('PDF, PNG or JPEG up to 10 MB. Afterwards the protocol counts as signed and can no longer be changed.'))])
                ->action(function (array $data, DeviceHandover $record): void {
                    DB::transaction(function () use ($data, $record): void {
                        DomainAttachments::upload($record, $data['file']);
                        $record->forceFill(['signed_at' => now()])->save();
                    });
                    $this->refreshFormData(['signed_at']);
                    Notification::make()->title(__('Signed protocol saved'))->success()->send();
                }),
            EditAction::make()->size('sm'),
            OperationsHistoryAction::make(),
        ];
    }
}
