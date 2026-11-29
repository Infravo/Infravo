<?php

namespace App\Filament\Resources\InvoiceInboxItems\Pages;

use App\Filament\FormLayout;
use App\Filament\InvoiceReviewForm;
use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use App\Filament\Resources\InvoiceInboxItems\InvoiceInboxItemResource;
use App\InvoiceReview;
use App\InvoiceRouting;
use App\Jobs\AnalyzeInvoice;
use App\Jobs\ExtractInvoiceFileAttachments;
use App\Models\InvoiceInboxItem;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ViewInvoiceInboxItem extends ViewRecord
{
    protected static string $resource = InvoiceInboxItemResource::class;

    #[Locked]
    public ?string $reviewedOriginalHash = null;

    #[Locked]
    public ?int $reviewedPrimaryFileId = null;

    public function getTitle(): string|Htmlable
    {
        $record = $this->getRecord();
        $subject = trim((string) $record->subject);

        return $record->source === 'mailbox' && $subject !== '' ? $subject : parent::getTitle();
    }

    public function refreshExtraction(): void
    {
        $this->record->refresh();
        $this->authorizeAccess();
    }

    protected function getHeaderActions(): array
    {
        return array_map(fn (Action $action): Action => $action->size('sm')->extraAttributes(['class' => 'infravo-invoice-header-action']), [
            Action::make('origin')->label(__('Open original entry'))->icon('heroicon-o-arrow-uturn-left')->color('gray')
                ->visible(fn (): bool => $this->record->split_from_id !== null)
                ->url(fn (): string => InvoiceInboxItemResource::getUrl('view', ['record' => $this->record->split_from_id])),
            Action::make('review')->label(__('Review and create approval'))->icon('heroicon-o-document-check')
                ->visible(fn (): bool => $this->record->document_approval_id === null && ! $this->record->isExtracting() && $this->record->status !== 'ignored' && ($this->record->primaryFile?->is_processable ?? true))
                ->authorize(fn (): bool => Gate::allows('update', $this->record))
                ->modalHeading(__('Review and forward invoice'))->modalWidth(Width::FourExtraLarge)
                ->modalDescription(fn (): string => (app(InvoiceRouting::class)->suggest($this->record, auth()->user()) !== null ? __('A confirmed assignment has been applied.').' ' : '').__('Please check the original, the amounts and the deadlines. “Request approval” completes the IT review; the selected person receives the approval request.'))
                ->modalSubmitActionLabel(__('Request approval'))->stickyModalFooter()
                ->schema(fn (Schema $schema): Schema => FormLayout::compact($schema)->components(InvoiceReviewForm::schema($this->record)))
                ->fillForm(function (): array {
                    $this->record = $this->record->fresh();
                    $this->reviewedOriginalHash = $this->record->sha256;
                    $this->reviewedPrimaryFileId = $this->record->primary_file_id;

                    return app(InvoiceReview::class)->defaults(auth()->user(), $this->record);
                })
                ->action(function (array $data, Schema $schema): void {
                    try {
                        app(InvoiceReview::class)->request(auth()->user(), $this->record, $data, $this->reviewedOriginalHash ?? '', $this->reviewedPrimaryFileId);
                    } catch (ValidationException $exception) {
                        $errors = [];
                        foreach ($exception->errors() as $field => $messages) {
                            $field = match ($field) {
                                'original', 'original_file', 'status', 'invoice_key' => 'reference',
                                'net_cents' => 'net_eur', 'gross_cents' => 'gross_eur',
                                'source_net_cents' => 'source_net_eur', 'source_gross_cents' => 'source_gross_eur',
                                default => $field,
                            };
                            $errors[$schema->getStatePath().'.'.$field] = $messages;
                        }
                        throw ValidationException::withMessages($errors);
                    }
                    $this->record = $this->record->fresh();
                    Notification::make()->title(__('Approval requested'))->success()->send();
                }),
            Action::make('document')->label(__('Open approval'))->icon('heroicon-o-arrow-top-right-on-square')
                ->visible(fn (): bool => $this->record->document_approval_id !== null)
                ->url(fn (): string => DocumentApprovalResource::getUrl('view', ['record' => $this->record->document_approval_id])),
            Action::make('retry')->label(__('Read again'))->color('gray')->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => $this->record->document_approval_id === null && ! $this->record->isExtracting())
                ->action(function (): void {
                    DB::transaction(function (): void {
                        $item = InvoiceInboxItem::lockForUpdate()->findOrFail($this->record->id);
                        Gate::authorize('update', $item);
                        abort_if($item->status === 'processing' || $item->document_approval_id !== null, 409);
                        $item->update(['status' => 'received', 'error' => null]);
                        foreach ($item->files()->where('mime_type', 'application/pdf')->where('attachments_status', 'failed')->get() as $file) {
                            $file->update(['attachments_status' => 'pending']);
                            ExtractInvoiceFileAttachments::dispatch($file->id)->afterCommit();
                        }
                        AnalyzeInvoice::dispatch($item->id)->afterCommit();
                    });
                    $this->redirect(static::getUrl(['record' => $this->record]), navigate: false);
                }),
            Action::make('ignore')->label(__('Ignore'))->color('gray')->requiresConfirmation()
                ->visible(fn (): bool => $this->record->document_approval_id === null && ! in_array($this->record->status, ['ignored', 'processing'], true))
                ->action(function (): void {
                    DB::transaction(function (): void {
                        $item = InvoiceInboxItem::lockForUpdate()->findOrFail($this->record->id);
                        Gate::authorize('update', $item);
                        abort_if($item->status === 'processing' || $item->document_approval_id !== null, 409);
                        $item->update(['status' => 'ignored']);
                    });
                    $this->redirect(static::getUrl(['record' => $this->record]), navigate: false);
                }),
        ]);
    }
}
