<?php

namespace App\Http\Controllers;

use App\OperationsFileStorage;
use Ardavan\FilamentFileExplorer\Contracts\FileExplorerAuthorizer;
use Ardavan\FilamentFileExplorer\Http\Controllers\MediaController;
use Ardavan\FilamentFileExplorer\Models\Folder;
use Ardavan\FilamentFileExplorer\Support\FolderTree;
use Illuminate\Http\Request;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OperationsMediaController extends MediaController
{
    protected function authorizeMedia(string $scopeKey, Media $media): void
    {
        abort_unless(OperationsFileStorage::containsMedia($media), 403);
        parent::authorizeMedia($scopeKey, $media);
    }

    public function zipFolder(Request $request, string $scopeKey, Folder $folder): StreamedResponse
    {
        abort_unless(app(FileExplorerAuthorizer::class)->canAccess($scopeKey, $request->integer('root')), 403);
        abort_unless(OperationsFileStorage::containsFolder($folder), 403);
        $folderIds = app(FolderTree::class)->descendantFolderIdsIncludingRoot((int) $folder->id);
        abort_if(Media::query()->where('model_type', Folder::class)->whereIn('model_id', $folderIds)
            ->where('collection_name', config('filament-file-explorer.collection'))
            ->where('disk', '!=', OperationsFileStorage::DISK)->exists(), 403);

        return parent::zipFolder($request, $scopeKey, $folder);
    }
}
