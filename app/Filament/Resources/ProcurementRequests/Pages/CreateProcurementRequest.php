<?php

namespace App\Filament\Resources\ProcurementRequests\Pages;

use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Models\ProcurementRequest;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateProcurementRequest extends CreateRecord
{
    protected static string $resource = ProcurementRequestResource::class;

    public function getSubheading(): ?string
    {
        return __('Requester: :name', ['name' => auth()->user()?->name]);
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return ProcurementRequest::open(auth()->user(), $data, $data['items'] ?? []);
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $key = in_array($field, ['title', 'justification', 'priority', 'required_date', 'support_ticket_id', 'approver_id'], true) ? $field : 'items';
                $errors['data.'.$key] = [...($errors['data.'.$key] ?? []), ...$messages];
            }
            throw ValidationException::withMessages($errors);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
