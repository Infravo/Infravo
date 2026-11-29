<?php

namespace App\Filament;

use App\Filament\Resources\InvoiceInboxItems\InvoiceInboxItemResource;
use App\Filament\Resources\InvoiceInboxItems\Pages\ViewInvoiceInboxItem;
use App\InvoiceAttachments;
use App\InvoiceMailIntake;
use App\Models\InvoiceInboxFile;
use App\Models\InvoiceInboxItem;
use Filament\Actions\Action;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class InvoiceDocuments
{
    /** @return array<Tab> */
    public static function tabs(InvoiceInboxItem $record): array
    {
        $files = $record->files;
        $tabs = $files->map(fn (InvoiceInboxFile $file): Tab => self::tab($record, $file))->all();
        if ($files->isEmpty() && ! $record->isEmailOriginal()) {
            $tabs[] = self::tab($record, null);
        }
        if (filled($record->email_path)) {
            $tabs[] = self::message($record);
        }

        return $tabs;
    }

    private static function message(InvoiceInboxItem $record): Tab
    {
        return Tab::make(__('E-mail message'))->key('email-message', isInheritable: false)->icon('heroicon-o-envelope')
            ->schema([ViewEntry::make('email_body')->hiddenLabel()->view('filament.components.invoice-email')
                ->registerActions([
                    Action::make('selectMessagePrimary')->label(__('As main document'))->icon('heroicon-o-document-check')->color('gray')->link()->size('sm')
                        ->visible(fn (): bool => ! $record->isEmailOriginal() && filled($record->email_sha256) && ! $record->isExtracting() && $record->document_approval_id === null && $record->status !== 'ignored')
                        ->authorize(fn (): bool => Gate::allows('update', $record))->requiresConfirmation()
                        ->modalDescription(__('The invoice details are read again from the e-mail text. Existing attachments are kept.'))
                        ->action(function (ViewInvoiceInboxItem $livewire) use ($record): void {
                            app(InvoiceMailIntake::class)->selectMessage(auth()->user(), $record);
                            $livewire->redirect(InvoiceInboxItemResource::getUrl('view', ['record' => $record]), navigate: false);
                        }),
                ])]);
    }

    private static function tab(InvoiceInboxItem $record, ?InvoiceInboxFile $file): Tab
    {
        $key = $file ? 'file-'.$file->id : 'original';
        $isPdf = ($file?->mime_type ?? $record->mime_type) === 'application/pdf';
        $preview = ViewEntry::make($file ? 'original_file_'.$file->id : 'original')->hiddenLabel()
            ->view('filament.components.invoice-inbox-original')->viewData(['file' => $file])
            ->registerActions($file ? [
                Action::make('selectPrimaryFile')->label(__('As main document'))->tooltip(__('Use as main document'))->icon('heroicon-o-document-check')->color('gray')->link()->size('sm')
                    ->extraAttributes(['aria-label' => __('Use as main document')])
                    ->visible(fn (): bool => $file->is_processable && $record->primary_file_id !== $file->id && ! $record->isExtracting() && $record->document_approval_id === null && $record->status !== 'ignored')
                    ->authorize(fn (): bool => Gate::allows('update', $record))->requiresConfirmation()
                    ->modalDescription(__('The recognised invoice details are read again for this file.'))
                    ->action(function (ViewInvoiceInboxItem $livewire) use ($record, $file): void {
                        app(InvoiceMailIntake::class)->selectPrimary(auth()->user(), $record, $file->id);
                        $livewire->redirect(InvoiceInboxItemResource::getUrl('view', ['record' => $record]), navigate: false);
                    }),
                Action::make('splitInvoiceFile')->label(__('Split off as a separate entry'))->tooltip(__('Split off as a separate entry'))->icon('heroicon-o-scissors')->color('gray')->iconButton()->size('sm')
                    ->disabled(fn (): bool => $file->attachments_status === 'processing')
                    ->visible(fn (): bool => $file->is_processable && ($record->files->count() > 1 || $record->isEmailOriginal()) && ! $record->isExtracting() && $record->document_approval_id === null && $record->status !== 'ignored')
                    ->authorize(fn (): bool => Gate::allows('update', $record))->requiresConfirmation()
                    ->modalHeading(__('Split off attachment as a separate invoice entry?'))
                    ->modalDescription(__('This file and its embedded attachments move to a separate entry. The original e-mail stays assigned.'))
                    ->action(function (ViewInvoiceInboxItem $livewire) use ($record, $file): void {
                        $separated = app(InvoiceMailIntake::class)->split(auth()->user(), $record, $file->id);
                        $livewire->redirect(InvoiceInboxItemResource::getUrl('view', ['record' => $separated]), navigate: false);
                    }),
            ] : []);
        $tabs = [Tab::make(__('Preview'))->key('preview-'.$key, isInheritable: false)->schema([$preview])];
        if ($isPdf) {
            $count = $record->getMedia(InvoiceAttachments::COLLECTION)->where('custom_properties.source_file_id', $file?->id)->count();
            $tabs[] = Tab::make(__('Embedded attachments'))->key('embedded-'.$key, isInheritable: false)->badge($count)->schema([self::attachments($file)]);
        }

        return Tab::make($file?->original_filename ?? $record->original_filename)->key($key, isInheritable: false)->icon('heroicon-o-document-text')
            ->schema([Tabs::make(__('View :key', ['key' => $key]))->key('views-'.$key, isInheritable: false)->extraAttributes(['class' => 'infravo-invoice-tabs'], merge: true)->tabs($tabs)]);
    }

    private static function attachments(?InvoiceInboxFile $file): ViewEntry
    {
        return ViewEntry::make($file ? 'embedded_attachments_'.$file->id : 'embedded_attachments')->label(__('Attachments'))->hiddenLabel()
            ->view('filament.components.invoice-attachments')->viewData(['file' => $file])
            ->state(fn (InvoiceInboxItem $record): Collection => $record->getMedia(InvoiceAttachments::COLLECTION)
                ->filter(fn (Media $media): bool => $media->getCustomProperty('source_file_id') === $file?->id))
            ->registerActions([
                Action::make('previewInvoiceAttachment')->label(__('Preview'))->tooltip(__('Preview'))->icon('heroicon-o-eye')->iconButton()
                    ->modalHeading(__('Attachment in the invoice PDF'))->modalWidth(Width::SevenExtraLarge)->stickyModalHeader()
                    ->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                    ->extraModalWindowAttributes(['class' => 'infravo-attachment-preview'])
                    ->modalContent(function (InvoiceInboxItem $record, array $arguments): View {
                        $attachment = InvoiceAttachments::find($record, $arguments['media_id'] ?? 0);
                        InvoiceAttachments::path($record, $attachment, preview: true);

                        return view('filament.components.invoice-inbox-preview', ['invoice' => $record, 'attachment' => $attachment]);
                    }),
            ]);
    }
}
