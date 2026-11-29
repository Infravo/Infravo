<?php

namespace App\Http\Controllers;

use App\DomainAttachments;
use App\Models\DocumentApproval;
use App\Models\DocumentDecision;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class DocumentApprovalController extends Controller
{
    public function sheet(DocumentApproval $document, DocumentDecision $decision): Response
    {
        Gate::authorize('view', $document);
        abort_unless($decision->document_approval_id === $document->id, 404);

        return response()->view('documents.approval-sheet', compact('document', 'decision'))
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    public function bundle(DocumentApproval $document): BinaryFileResponse
    {
        Gate::authorize('view', $document);
        $decision = $document->decisions()->whereKey($document->approved_decision_id)->where('outcome', 'approved')->firstOrFail();
        $version = $document->versions()->with('media')->whereKey($decision->document_version_id)->firstOrFail();
        $originalPath = DomainAttachments::path($version->media);
        abort_unless(hash_equals($version->sha256, hash_file('sha256', $originalPath)), 409);
        $path = tempnam(sys_get_temp_dir(), 'infravo-document-');
        $zip = new ZipArchive;
        abort_unless($path !== false && $zip->open($path, ZipArchive::OVERWRITE) === true, 500);
        try {
            $zip->addFile($originalPath, 'Original/'.basename(str_replace('\\', '/', $version->filename)));
            $zip->addFromString('Freigabevermerk.html', view('documents.approval-sheet', compact('document', 'decision'))->render());
            $zip->addFromString('Nachweis.json', json_encode(['document' => $document->number, 'decision_id' => $decision->id,
                'decision' => $decision->outcome, 'decided_at' => $decision->created_at->toIso8601String(),
                'actor' => $decision->actor_name, 'snapshot' => $decision->snapshot, 'authority' => $decision->authority,
                'original_sha256' => $version->sha256, 'fingerprint' => $decision->fingerprint], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } finally {
            $zip->close();
        }

        return response()->download($path, $document->number.'-Freigabepaket.zip', [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }
}
