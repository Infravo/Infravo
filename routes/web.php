<?php

use App\Http\Controllers\AvatarController;
use App\Http\Controllers\BrandingController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\DeviceHandoverController;
use App\Http\Controllers\DocumentApprovalController;
use App\Http\Controllers\DomainAttachmentController;
use App\Http\Controllers\InvoiceInboxController;
use App\Http\Controllers\SystemUpdatesStatusController;
use App\Http\Controllers\WebAppManifestController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/app');

Route::get('/app/invoice-originals/{invoice}/message/download', [InvoiceInboxController::class, 'message'])
    ->middleware('auth')->name('infravo.invoices.message');

Route::get('/app/invoice-originals/{invoice}/{mode?}', InvoiceInboxController::class)
    ->whereIn('mode', ['download', 'preview'])->middleware('auth')->name('infravo.invoices.original');

Route::get('/app/invoice-originals/{invoice}/attachments/{media}/{mode?}', [InvoiceInboxController::class, 'attachment'])
    ->whereIn('mode', ['download', 'preview'])->middleware('auth')->name('infravo.invoices.attachment');

Route::get('/app/invoice-originals/{invoice}/files/{file}/{mode?}', [InvoiceInboxController::class, 'file'])
    ->whereIn('mode', ['download', 'preview'])->middleware('auth')->name('infravo.invoices.file');

Route::get('/app/handovers/{handover}/pdf', [DeviceHandoverController::class, 'pdf'])
    ->middleware('auth')->name('infravo.handovers.pdf');

Route::get('/calendar/{token}.ics', CalendarFeedController::class)
    ->where('token', '[A-Za-z0-9]+')->middleware('throttle:60,1')->name('calendar.feed');

Route::get('/{panel}/manifest.webmanifest', WebAppManifestController::class)
    ->whereIn('panel', ['app', 'support'])->name('webapp.manifest');

Route::get('/branding/{filename}', BrandingController::class)
    ->where('filename', '[0-9a-f-]{36}\.(png|jpe?g|webp)')->name('branding.image');

Route::get('/app/system-updates/status', SystemUpdatesStatusController::class)->middleware('auth')->name('infravo.system-updates.status');

Route::get('/avatars/{user}', AvatarController::class)->whereNumber('user')->middleware('auth')->name('avatars.show');

Route::get('/app/attachments/{media}', DomainAttachmentController::class)
    ->middleware('auth')->name('infravo.attachments.download');

Route::get('/app/attachments/{ownerType}/{owner}/{media}', [DomainAttachmentController::class, 'download'])
    ->whereIn('ownerType', ['asset', 'contract', 'budget-expense', 'procurement', 'document', 'ticket', 'handover'])
    ->middleware('auth')->name('infravo.attachments.file');

Route::get('/app/attachments/{ownerType}/{owner}/{media}/preview', [DomainAttachmentController::class, 'preview'])
    ->whereIn('ownerType', ['asset', 'contract', 'budget-expense', 'procurement', 'document', 'ticket'])
    ->middleware('auth')->name('infravo.attachments.preview');

Route::get('/app/document-approvals/{document}/decisions/{decision}/sheet', [DocumentApprovalController::class, 'sheet'])
    ->middleware('auth')->name('infravo.documents.sheet');

Route::get('/app/document-approvals/{document}/bundle', [DocumentApprovalController::class, 'bundle'])
    ->middleware('auth')->name('infravo.documents.bundle');

/**
 * Until 1.0.0 the IT panel lived under /infravo. Old bookmarks, e-mail links and the health check of older CLIs are forwarded.
 */
Route::permanentRedirect('/infravo/{path?}', '/app/{path?}')->where('path', '.*');
