<?php

namespace App\Filament\Resources\ProcurementRequests\Pages;

use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class EditProcurementRequest extends EditRecord
{
    protected static string $resource = ProcurementRequestResource::class;

    #[Locked]
    public int $expectedRevision;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->expectedRevision = $this->getRecord()->revision;
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['items'] = $this->getRecord()->items()->get()->map(fn ($item): array => $item->toArray() + ['quantity' => $item->quantity, 'unit_price_eur' => $item->unit_price_eur])->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $record->revise(auth()->user(), $data, $data['items'] ?? [], $this->expectedRevision);
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $key = in_array($field, ['title', 'justification', 'priority', 'required_date', 'support_ticket_id', 'approver_id'], true) ? $field : 'items';
                $errors['data.'.$key] = [...($errors['data.'.$key] ?? []), ...$messages];
            }
            throw ValidationException::withMessages($errors);
        }
        $this->expectedRevision = $record->revision;

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
