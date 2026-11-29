<?php

use App\Http\Controllers\AvatarController;
use App\Http\Controllers\BrandingController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\DeviceHandoverController;
use App\Http\Controllers\DocumentApprovalController;
use App\Http\Controllers\DomainAttachmentController;
use App\Http\Controllers\InvoiceInboxController;
use App\Http\Controllers\SystemUpdatesStatusController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/infravo');

Route::get('/infravo/invoice-originals/{invoice}/message/download', [InvoiceInboxController::class, 'message'])
    ->middleware('auth')->name('infravo.invoices.message');

Route::get('/infravo/invoice-originals/{invoice}/{mode?}', InvoiceInboxController::class)
    ->whereIn('mode', ['download', 'preview'])->middleware('auth')->name('infravo.invoices.original');

Route::get('/infravo/invoice-originals/{invoice}/attachments/{media}/{mode?}', [InvoiceInboxController::class, 'attachment'])
    ->whereIn('mode', ['download', 'preview'])->middleware('auth')->name('infravo.invoices.attachment');

Route::get('/infravo/invoice-originals/{invoice}/files/{file}/{mode?}', [InvoiceInboxController::class, 'file'])
    ->whereIn('mode', ['download', 'preview'])->middleware('auth')->name('infravo.invoices.file');

Route::get('/infravo/handovers/{handover}/pdf', [DeviceHandoverController::class, 'pdf'])
    ->middleware('auth')->name('infravo.handovers.pdf');

Route::get('/calendar/{token}.ics', CalendarFeedController::class)
    ->where('token', '[A-Za-z0-9]+')->middleware('throttle:60,1')->name('calendar.feed');

Route::get('/branding/{filename}', BrandingController::class)
    ->where('filename', '[0-9a-f-]{36}\.(png|jpe?g|webp)')->name('branding.image');

Route::get('/infravo/system-updates/status', SystemUpdatesStatusController::class)->middleware('auth')->name('infravo.system-updates.status');

Route::get('/avatars/{user}', AvatarController::class)->whereNumber('user')->middleware('auth')->name('avatars.show');

Route::get('/infravo/attachments/{media}', DomainAttachmentController::class)
    ->middleware('auth')->name('infravo.attachments.download');

Route::get('/infravo/attachments/{ownerType}/{owner}/{media}', [DomainAttachmentController::class, 'download'])
    ->whereIn('ownerType', ['asset', 'contract', 'budget-expense', 'procurement', 'document', 'ticket', 'handover'])
    ->middleware('auth')->name('infravo.attachments.file');

Route::get('/infravo/attachments/{ownerType}/{owner}/{media}/preview', [DomainAttachmentController::class, 'preview'])
    ->whereIn('ownerType', ['asset', 'contract', 'budget-expense', 'procurement', 'document', 'ticket'])
    ->middleware('auth')->name('infravo.attachments.preview');

Route::get('/infravo/document-approvals/{document}/decisions/{decision}/sheet', [DocumentApprovalController::class, 'sheet'])
    ->middleware('auth')->name('infravo.documents.sheet');

Route::get('/infravo/document-approvals/{document}/bundle', [DocumentApprovalController::class, 'bundle'])
    ->middleware('auth')->name('infravo.documents.bundle');
