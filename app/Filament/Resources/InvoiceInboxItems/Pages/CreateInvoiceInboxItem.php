<?php

namespace App\Filament\Resources\InvoiceInboxItems\Pages;

use App\Filament\Resources\InvoiceInboxItems\InvoiceInboxItemResource;
use App\InvoiceIntake;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateInvoiceInboxItem extends CreateRecord
{
    protected static string $resource = InvoiceInboxItemResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        return app(InvoiceIntake::class)->upload(auth()->user(), $data['original_file']);
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label(__('Upload and read'));
    }

    protected function getRedirectUrl(): string
    {
        return InvoiceInboxItemResource::getUrl('view', ['record' => $this->record]);
    }
}
