<?php

namespace App\Filament\Resources\DocumentApprovals\Pages;

use App\DocumentAccess;
use App\Eur;
use App\Filament\OperationsForms;
use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use App\Models\DocumentApproval;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\Locked;

class ViewDocumentApproval extends ViewRecord
{
    #[Locked]
    public int $displayedRevision;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->displayedRevision = $this->record->revision;
    }

    protected static string $resource = DocumentApprovalResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label(__('Revise')),
            Action::make('restartReview')->label(__('Restart review'))->color('gray')->outlined()
                ->visible(fn (): bool => DocumentAccess::canReview(auth()->user()) && $this->record->status === 'approved')
                ->requiresConfirmation()->modalDescription(__('The previous decision is kept. Approval must be granted again before processing continues.'))
                ->action(fn () => $this->changed($this->record->revise(auth()->user(), [], null, $this->displayedRevision, true))),
            Action::make('submitReview')->label(__('Complete IT review'))->icon('heroicon-o-check-badge')
                ->visible(fn (): bool => DocumentAccess::canReview(auth()->user()) && in_array($this->record->status, ['draft', 'changes_requested', 'rejected'], true))
                ->schema([Textarea::make('note')->label(__('IT review note'))->maxLength(5000)])
                ->requiresConfirmation()->modalDescription(__('The original, the amounts and the deadlines are submitted to the selected approver for approval.'))
                ->action(fn (array $data) => $this->changed($this->record->submitForApproval(auth()->user(), $data['note'] ?? null, $this->displayedRevision))),
            ...array_map(fn (string $outcome): Action => Action::make($outcome)->label(match ($outcome) {
                'approved' => __('Approve'), 'rejected' => __('Reject'), default => __('Query')
            })
                ->color($outcome === 'approved' ? 'primary' : ($outcome === 'rejected' ? 'danger' : 'gray'))
                ->outlined($outcome !== 'approved')->visible(fn (): bool => $this->record->canDecide(auth()->user()))
                ->requiresConfirmation()->modalDescription(fn (): string => __(':number · Original version :version · :net net / :gross gross. The decision applies to exactly this review state.', ['number' => $this->record->number, 'version' => $this->record->currentVersion()->number, 'net' => Eur::format($this->record->net_cents), 'gross' => Eur::format($this->record->gross_cents)]))
                ->schema([Textarea::make('reason')->label($outcome === 'approved' ? __('Approval note (optional)') : __('Reason'))->required($outcome !== 'approved')->maxLength(5000)])
                ->action(fn (array $data) => $this->changed($this->record->decide(auth()->user(), $outcome, $data['reason'] ?? null, $this->displayedRevision))),
                ['approved', 'changes_requested', 'rejected']),
            Action::make('fulfill')->label(fn (): string => $this->record->type === 'offer' ? __('Record order') : __('Hand over to accounting'))
                ->icon('heroicon-o-arrow-right-circle')->visible(fn (): bool => DocumentAccess::canReview(auth()->user()) && $this->record->status === 'approved')
                ->schema([
                    TextInput::make('reference')->label(fn (): string => $this->record->type === 'offer' ? __('Order number / order reference') : __('Handover reference'))->required()->maxLength(255),
                    OperationsForms::users('accountant_id', __('Accounting'))->options(fn (): array => OperationsForms::userOptions(User::orderBy('name')->get()->filter(fn (User $user): bool => DocumentAccess::canAccount($user))->pluck('name', 'id')->all()))
                        ->visible(fn (): bool => $this->record->type !== 'offer')->required(fn (): bool => $this->record->type !== 'offer'),
                ])->requiresConfirmation()->modalDescription(fn (): string => $this->record->type === 'offer' ? __('Please confirm that the order has been placed and enter the order number or order reference.') : __('The selected accounting contact receives a notification with access to the original and the approval note.'))
                ->action(fn (array $data) => $this->changed($this->record->fulfill(auth()->user(), $data['reference'], isset($data['accountant_id']) ? (int) $data['accountant_id'] : null, $this->displayedRevision))),
            Action::make('complete')->label(__('Complete case'))->color('gray')->outlined()
                ->visible(fn (): bool => in_array($this->record->status, ['ordered', 'handed_over'], true)
                    && (DocumentAccess::canReview(auth()->user()) || ($this->record->accountant_id === auth()->id() && DocumentAccess::canAccount(auth()->user()))))
                ->requiresConfirmation()->action(fn () => $this->changed($this->record->complete(auth()->user(), $this->displayedRevision))),
            Action::make('bundle')->label(__('Original + approval note'))->icon('heroicon-o-arrow-down-tray')->color('gray')->outlined()
                ->visible(fn (): bool => $this->record->approved_decision_id !== null)
                ->url(fn (): string => route('infravo.documents.bundle', ['document' => $this->record]))->openUrlInNewTab(),
            Action::make('comment')->label(__('Add comment'))->icon('heroicon-o-chat-bubble-left')->color('gray')->outlined()
                ->schema([Textarea::make('body')->label(__('Comment'))->required()->maxLength(5000)])
                ->action(function (array $data): void {
                    $this->record->addComment(auth()->user(), $data['body']);
                    $this->changed($this->record->refresh());
                }),
            Action::make('cancel')->label(__('Cancel case'))->color('danger')->outlined()
                ->visible(fn (): bool => DocumentAccess::canReview(auth()->user()) && $this->record->isEditable())
                ->schema([Textarea::make('reason')->label(__('Reason'))->required()->maxLength(5000)])
                ->requiresConfirmation()->action(fn (array $data) => $this->changed($this->record->cancel(auth()->user(), $data['reason'], $this->displayedRevision))),
            OperationsHistoryAction::make(),
        ];
    }

    private function changed(DocumentApproval $record): void
    {
        $this->record = $record;
        $this->displayedRevision = $record->revision;
        $this->record->unsetRelations();
        Notification::make()->title(__('Case updated'))->success()->send();
    }
}
