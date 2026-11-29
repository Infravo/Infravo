<?php

namespace App\Filament;

use App\Filament\Support\Resources\SupportApprovals\Pages\ViewSupportApproval;
use App\Models\SupportTicket;
use App\Models\User;
use App\SupportAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

final class SupportApprovalActions
{
    public static function decide(bool $approved): Action
    {
        return Action::make($approved ? 'approveHardware' : 'rejectHardware')
            ->label($approved ? __('Approve request') : __('Reject'))->color($approved ? 'success' : 'danger')
            ->modalHeading($approved ? __('Approve hardware request') : __('Reject hardware request'))
            ->modalDescription(fn (SupportTicket $record): string => $record->number.' · '.$record->subject)
            ->modalSubmitActionLabel($approved ? __('Approve request') : __('Reject'))
            ->visible(fn (SupportTicket $record): bool => $record->approval_status === 'pending' && auth()->user() instanceof User && SupportAccess::canReviewApproval(auth()->user(), $record))
            ->authorize(fn (SupportTicket $record): bool => auth()->user() instanceof User && SupportAccess::canReviewApproval(auth()->user(), $record))
            ->schema([Textarea::make('reason')->label($approved ? __('Comment (optional)') : __('Reason for rejection'))->required(! $approved)->rules(['nullable', 'string'])->maxLength(2000)->validationMessages(['required' => __('Please give a reason for the rejection.'), 'string' => __('Please enter the reason as text.'), 'max' => __('The reason may contain at most 2,000 characters.')])])
            ->action(function (SupportTicket $record, array $data, ViewSupportApproval $livewire) use ($approved): void {
                try {
                    $record->decideApproval(auth()->user(), $approved, $data['reason'] ?? null, $livewire->reviewedRevision);
                } catch (ValidationException $exception) {
                    self::rethrowValidation($exception, $livewire);
                }
                Notification::make()->success()->title($approved ? __('Hardware request approved') : __('Hardware request rejected'))->send();
            });
    }

    public static function assignApprover(): Action
    {
        return Action::make('assignSupportApprover')->label(__('Assign head of department'))->color('gray')->outlined()
            ->modalHeading(__('Assign approving manager'))
            ->modalDescription(fn (Model $record): string => __('Assignment for :name. Open hardware requests then need a new approval.', ['name' => self::requester($record)->name]))
            ->visible(fn (Model $record): bool => auth()->user() instanceof User && auth()->id() !== self::requester($record)->id && SupportAccess::canManageApprovers(auth()->user()))
            ->authorize(fn (): bool => auth()->user() instanceof User && SupportAccess::canManageApprovers(auth()->user()))
            ->schema([
                OperationsForms::users('support_approver_id', __('Department head'))->rules(['nullable', 'integer'])
                    ->options(fn (Model $record): array => OperationsForms::userOptions(SupportAccess::approverOptions(self::requester($record))))
                    ->placeholder(__('No manager assigned yet'))
                    ->helperText(__('Only managers with approval authority are offered. Without an assignment the hardware approval stays pending.')),
            ])
            ->fillForm(fn (Model $record): array => ['support_approver_id' => self::requester($record)->support_approver_id])
            ->action(function (Model $record, array $data, Component $livewire): void {
                try {
                    self::requester($record)->assignSupportApprover(filled($data['support_approver_id'] ?? null) ? (int) $data['support_approver_id'] : null, auth()->user());
                } catch (ValidationException $exception) {
                    self::rethrowValidation($exception, $livewire);
                }
                $record->refresh();
                if ($record instanceof SupportTicket && method_exists($livewire, 'refreshFormData')) {
                    $livewire->refreshFormData(['status', 'category', 'priority', 'assignee_id']);
                }
                Notification::make()->success()->title(__('Manager assignment saved'))->send();
            });
    }

    private static function requester(Model $record): User
    {
        abort_unless($record instanceof SupportTicket || $record instanceof User, 404);

        return $record instanceof SupportTicket ? $record->requester()->firstOrFail() : User::findOrFail($record->getKey());
    }

    private static function rethrowValidation(ValidationException $exception, Component $livewire): never
    {
        $prefix = $livewire->getSchema('mountedActionSchema'.$livewire->getMountedAction()->getNestingIndex())->getStatePath();
        throw ValidationException::withMessages(collect($exception->errors())
            ->mapWithKeys(fn (array $messages, string $field): array => [$prefix.'.'.$field => $messages])->all());
    }
}
