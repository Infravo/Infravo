<?php

namespace App\Filament;

use App\DomainAttachments;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\ViewEntry;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class OperationsAttachmentActions
{
    public static function entry(): ViewEntry
    {
        return ViewEntry::make('attachments')->label(__('Attachments'))->columnSpanFull()
            ->view('filament.components.domain-attachments')
            ->state(function (Model $record): Collection {
                Gate::authorize('view', $record);

                return $record->media()->where('collection_name', 'attachments')->where('disk', DomainAttachments::DISK)->get();
            })
            ->registerActions([
                Action::make('previewAttachment')->label(__('Preview'))->tooltip(__('Preview'))->icon('heroicon-o-eye')->iconButton()->color('primary')
                    ->authorize(fn (Model $record): bool => Gate::allows('view', $record))
                    ->modalHeading(__('File preview'))->modalWidth(Width::SevenExtraLarge)
                    ->stickyModalHeader()->stickyModalFooter()
                    ->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                    ->extraModalWindowAttributes(['class' => 'infravo-attachment-preview'])
                    ->modalContent(function (Model $record, array $arguments): View {
                        $media = DomainAttachments::findForRecord($record, $arguments['media_id'] ?? 0);
                        DomainAttachments::previewPath($media);

                        return view('filament.components.domain-attachment-preview', ['owner' => $record, 'media' => $media]);
                    }),
            ]);
    }

    public static function uploadAction(): Action
    {
        return Action::make('uploadAttachment')->label(__('Add attachment'))->color('gray')->outlined()->size('sm')->icon('heroicon-o-paper-clip')
            ->authorize(fn ($livewire): bool => Gate::allows('uploadAttachment', $livewire->getRecord()))
            ->schema([FileUpload::make('file')->label(__('File'))->storeFiles(false)->acceptedFileTypes(['application/pdf', 'image/png', 'image/jpeg'])->maxSize(10240)->required()
                ->helperText(__('PDF, PNG or JPEG up to 10 MB. Only authorised users of this entry can download the file.'))])
            ->action(function (array $data, $livewire): void {
                DomainAttachments::upload($livewire->getRecord(), $data['file']);
                $livewire->getRecord()->unsetRelation('media');
                Notification::make()->title(__('Attachment saved'))->success()->send();
            });
    }

    public static function forRecord(): array
    {
        return [
            static::uploadAction(),
            Action::make('downloadAttachment')->label(__('Download attachment'))->color('gray')->outlined()->size('sm')->icon('heroicon-o-arrow-down-tray')
                ->authorize(fn ($livewire): bool => Gate::allows('view', $livewire->getRecord()))
                ->visible(fn ($livewire): bool => static::hasAttachments($livewire->getRecord()))
                ->schema([Select::make('media_id')->label(__('Attachment'))->options(fn ($livewire): array => $livewire->getRecord()->media()->where('collection_name', 'attachments')->pluck('name', 'id')->all())->required()])
                ->action(function (array $data, $livewire) {
                    $owner = $livewire->getRecord();
                    Gate::authorize('view', $owner);
                    $media = $owner->media()->where('collection_name', 'attachments')->findOrFail($data['media_id']);

                    return response()->download(DomainAttachments::path($media), basename($media->file_name), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'])->setPrivate();
                }),
            Action::make('deleteAttachment')->label(__('Delete attachment'))->color('danger')->outlined()->size('sm')->icon('heroicon-o-trash')
                ->authorize(fn ($livewire): bool => Gate::allows('deleteAttachment', $livewire->getRecord()))
                ->visible(fn ($livewire): bool => static::hasAttachments($livewire->getRecord()))
                ->schema([Select::make('media_id')->label(__('Attachment'))->options(fn ($livewire): array => $livewire->getRecord()->media()->where('collection_name', 'attachments')->pluck('name', 'id')->all())->required()])
                ->requiresConfirmation()->action(function (array $data, $livewire): void {
                    DomainAttachments::remove($livewire->getRecord(), (int) $data['media_id']);
                    $livewire->getRecord()->unsetRelation('media');
                    Notification::make()->title(__('Attachment deleted'))->success()->send();
                }),
        ];
    }

    private static function hasAttachments(Model $record): bool
    {
        return $record->media()->where('collection_name', 'attachments')->exists();
    }
}
