<?php

namespace App\Filament\Resources\DocumentApprovals\Pages;

use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditDocumentApproval extends EditRecord
{
    protected static string $resource = DocumentApprovalResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'net_eur' => $this->record->net_eur, 'gross_eur' => $this->record->gross_eur,
            'expected_revision' => $this->record->revision, 'original_file' => null];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $record->revise(auth()->user(), $data, $data['original_file'] ?? null, (int) $data['expected_revision']);
    }

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }

    protected function getRedirectUrl(): string
    {
        return DocumentApprovalResource::getUrl('view', ['record' => $this->record]);
    }
}
