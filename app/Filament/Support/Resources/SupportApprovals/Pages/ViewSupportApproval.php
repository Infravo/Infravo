<?php

namespace App\Filament\Support\Resources\SupportApprovals\Pages;

use App\Filament\Support\Resources\SupportApprovals\SupportApprovalResource;
use App\Filament\SupportApprovalActions;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\Locked;

class ViewSupportApproval extends ViewRecord
{
    protected static string $resource = SupportApprovalResource::class;

    #[Locked]
    public int $reviewedRevision;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->reviewedRevision = $this->getRecord()->approval_revision;
    }

    protected function getHeaderActions(): array
    {
        return [SupportApprovalActions::decide(true), SupportApprovalActions::decide(false)];
    }
}
