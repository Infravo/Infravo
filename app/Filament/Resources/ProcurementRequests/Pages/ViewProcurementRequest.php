<?php

namespace App\Filament\Resources\ProcurementRequests\Pages;

use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Jobs\SendProcurementToSap;
use App\Jobs\SyncProcurementFromSap;
use App\Models\BudgetLine;
use App\Models\ProcurementRequest;
use App\Policies\ProcurementRequestPolicy;
use App\ProcurementAccess;
use App\ProcurementStatus as S;
use App\Services\Sap\ServiceLayerClient;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ViewProcurementRequest extends ViewRecord
{
    protected static string $resource = ProcurementRequestResource::class;

    #[Locked]
    public int $expectedRevision;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->expectedRevision = $this->getRecord()->revision;
    }

    protected function getHeaderActions(): array
    {
        $decisions = [];
        foreach ([true, false] as $approved) {
            $decisions[] = Action::make($approved ? 'approveOrder' : 'rejectOrder')
                ->label($approved ? __('Approve order') : __('Reject order'))->color($approved ? 'success' : 'danger')->size('sm')
                ->authorize(fn (ProcurementRequest $record): bool => $record->canDecideOrderApproval(auth()->user()))
                ->schema([Textarea::make('reason')->label($approved ? __('Comment (optional)') : __('Reason for rejection'))->required(! $approved)->maxLength(2000)])
                ->action(function (ProcurementRequest $record, array $data) use ($approved): void {
                    try {
                        $record->decideOrderApproval(auth()->user(), $approved, $data['reason'] ?? null, $this->expectedRevision);
                    } catch (ValidationException $exception) {
                        $prefix = $this->getSchema('mountedActionSchema'.$this->getMountedAction()->getNestingIndex())->getStatePath();
                        throw ValidationException::withMessages([$prefix.'.reason' => $exception->validator->errors()->all()]);
                    }
                    $this->expectedRevision = $record->revision;
                    $this->refreshFormData(['approval_status', 'approval_decided_by_name', 'approval_decided_at']);
                    Notification::make()->success()->title($approved ? __('Order approval granted') : __('Order approval rejected'))->send();
                });
        }
        $requestOrderApproval = Action::make('requestOrderApproval')->label(__('Request approval again'))->icon('heroicon-o-arrow-path')
            ->authorize(fn (ProcurementRequest $record): bool => (new ProcurementRequestPolicy)->requestApproval(auth()->user(), $record))
            ->modalDescription(__('The previous approval becomes invalid. Requests already approved for handover keep their items; the SAP transfer waits for the new order approval.'))
            ->fillForm(fn (ProcurementRequest $record): array => $record->only(['approver_id', 'support_ticket_id']))
            ->schema(ProcurementRequestResource::approvalFields())
            ->action(function (ProcurementRequest $record, array $data): void {
                try {
                    $record->requestOrderApproval(auth()->user(), $data, $this->expectedRevision);
                } catch (ValidationException $exception) {
                    $prefix = $this->getSchema('mountedActionSchema'.$this->getMountedAction()->getNestingIndex())->getStatePath();
                    throw ValidationException::withMessages([$prefix.'.approver_id' => $exception->validator->errors()->all()]);
                }
                $this->expectedRevision = $record->revision;
                $this->refreshFormData(['status', 'approver_id', 'support_ticket_id', 'approval_status']);
                Notification::make()->success()->title(__('Approval requested again'))->send();
            });

        $transitions = [];
        foreach ([['submit', __('Submit'), S::Submitted, 'primary'], ['review', __('Take over IT review'), S::InReview, 'primary'], ['forward', __('Request existing management approval'), S::PendingApproval, 'primary'],
            ['approve', __('Approve'), S::Approved, 'success'], ['changes', __('Query'), S::ChangesRequested, 'warning'], ['reject', __('Reject'), S::Rejected, 'danger'],
            ['cancel', __('Cancel'), S::Cancelled, 'danger'], ['complete', __('Complete'), S::Completed, 'success']] as [$name, $label, $to, $color]) {
            $transitions[$name] = Action::make($name)->label($label)->color($color)->size('sm')
                ->authorize(fn (ProcurementRequest $record): bool => (new ProcurementRequestPolicy)->transition(auth()->user(), $record, $to) && ! ($record->status === S::InReview && (($to === S::Approved && $record->requiresManagementApproval()) || ($to === S::PendingApproval && ! $record->requiresManagementApproval()))))
                ->requiresConfirmation()->schema([Textarea::make('comment')->label(__('Reason / comment'))->maxLength(2000)->required(in_array($to, [S::Rejected, S::ChangesRequested, S::Cancelled], true))])
                ->action(function (ProcurementRequest $record, array $data) use ($to): void {
                    try {
                        $record->transitionTo($to, auth()->user(), $data['comment'] ?? null, $this->expectedRevision);
                    } catch (ValidationException $exception) {
                        $prefix = $this->getSchema('mountedActionSchema'.$this->getMountedAction()->getNestingIndex())->getStatePath();
                        throw ValidationException::withMessages([$prefix.'.comment' => $exception->validator->errors()->all()]);
                    }
                    $this->expectedRevision = $record->revision;
                    $this->refreshFormData(['status']);
                    Notification::make()->title($to->getLabel())->success()->send();
                });
        }
        $account = Action::make('account')->label(__('Budget and SAP assignment'))->icon('heroicon-o-banknotes')
            ->authorize(fn (ProcurementRequest $record): bool => ProcurementAccess::canReview(auth()->user()) && $record->status === S::InReview)
            ->fillForm(fn (ProcurementRequest $record): array => ['budget_line_id' => $record->budget_line_id, 'cost_center' => $record->cost_center,
                'mappings' => $record->items()->get()->map(fn ($item): array => $item->only(['id', 'description', 'sap_item_code', 'sap_gl_account', 'sap_vendor_code']))->all()])
            ->schema([
                Select::make('budget_line_id')->label(__('Budget line'))->options(fn (): array => BudgetLine::with('budget')->get()->filter(fn (BudgetLine $line): bool => Gate::allows('view', $line))->mapWithKeys(fn (BudgetLine $line): array => [$line->id => $line->budget->year.' · '.$line->code.' · '.$line->name])->all())->searchable()->required(),
                TextInput::make('cost_center')->label(__('Cost center'))->maxLength(80)->required(),
                Repeater::make('mappings')->label(__('SAP items'))->addable(false)->deletable(false)->reorderable(false)->schema([
                    Hidden::make('id'), TextInput::make('description')->label(__('Item'))->disabled()->dehydrated(false),
                    TextInput::make('sap_item_code')->label(__('SAP item'))->maxLength(80), TextInput::make('sap_gl_account')->label(__('G/L account'))->maxLength(80), TextInput::make('sap_vendor_code')->label(__('SAP supplier'))->maxLength(80),
                ])->helperText(__('SAP documents need either items throughout or services with a G/L account throughout.')),
            ])->action(function (ProcurementRequest $record, array $data): void {
                $record->account(auth()->user(), $data, $data['mappings'] ?? [], $this->expectedRevision);
                $this->expectedRevision = $record->revision;
                $this->refreshFormData(['budget_line_id', 'cost_center']);
            });
        $sendSap = Action::make('sendSap')->label(__('Send to SAP / retry'))->icon('heroicon-o-paper-airplane')->requiresConfirmation()
            ->authorize(fn (ProcurementRequest $record): bool => ProcurementAccess::canReview(auth()->user()) && ServiceLayerClient::enabled() && in_array($record->status, [S::Approved, S::SapError], true))
            ->action(function (ProcurementRequest $record): void {
                abort_unless(ProcurementAccess::canReview(auth()->user()) && ServiceLayerClient::enabled(), 403);
                SendProcurementToSap::dispatch($record->id);
            });
        $syncSap = Action::make('syncSap')->label(__('Sync with SAP'))->icon('heroicon-o-arrow-path-rounded-square')
            ->authorize(fn (ProcurementRequest $record): bool => ProcurementAccess::canReview(auth()->user()) && ServiceLayerClient::enabled() && in_array($record->status, [S::SentToSap, S::Ordered, S::PartiallyReceived, S::Received], true))
            ->action(function (ProcurementRequest $record): void {
                abort_unless(ProcurementAccess::canReview(auth()->user()) && ServiceLayerClient::enabled(), 403);
                SyncProcurementFromSap::dispatch($record->id);
            });

        $cancel = $transitions['cancel']->icon('heroicon-o-x-circle');
        unset($transitions['cancel']);

        return [
            ...$decisions, ...array_values($transitions),
            EditAction::make()->color('gray')->outlined()->size('sm')->visible(fn (): bool => static::getResource()::hasPage('edit')),
            ActionGroup::make([
                ActionGroup::make([$requestOrderApproval, $account, $sendSap, $syncSap])->dropdown(false),
                ActionGroup::make([
                    Action::make('statusHistory')->label(__('Status history'))->icon('heroicon-o-clipboard-document-list')
                        ->authorize(fn (ProcurementRequest $record): bool => Gate::allows('view', $record))
                        ->slideOver()->modalWidth(Width::ThreeExtraLarge)->stickyModalHeader()->stickyModalFooter()
                        ->modalHeading(__('Status and decision history'))->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                        ->extraModalWindowAttributes(['class' => 'infravo-history-drawer'])->schema([ProcurementRequestResource::statusHistory()]),
                    OperationsHistoryAction::make(),
                ])->dropdown(false),
                ActionGroup::make(OperationsAttachmentActions::forRecord())->dropdown(false),
                ActionGroup::make([$cancel])->dropdown(false),
            ])->label(__('More actions'))->icon('heroicon-m-ellipsis-horizontal')->button()->color('gray')->outlined()->size('sm'),
        ];
    }
}
