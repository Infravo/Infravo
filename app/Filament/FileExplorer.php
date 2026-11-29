<?php

namespace App\Filament;

use App\OperationsFileStorage;
use Ardavan\FilamentFileExplorer\Contracts\FileExplorerAuthorizer;
use Ardavan\FilamentFileExplorer\Livewire\FileExplorer as BaseFileExplorer;
use Ardavan\FilamentFileExplorer\Models\Folder;
use Livewire\Attributes\Locked;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class FileExplorer extends BaseFileExplorer
{
    #[Locked]
    public string $scopeKey = OperationsFileStorage::SCOPE;

    #[Locked]
    public int $rootFolderId = 0;

    #[Locked]
    public ?Folder $currentFolder = null;

    public function boot(): void
    {
        abort_unless(auth()->user()?->hasRole('super_admin') ?? false, 403);
    }

    public function hydrate(): void
    {
        abort_unless(app(FileExplorerAuthorizer::class)->canAccess($this->scopeKey, $this->rootFolderId), 403);
        $this->assertUnderRoot($this->currentFolder);
    }

    public function loadFolders(): void
    {
        abort_unless(app(FileExplorerAuthorizer::class)->canAccess($this->scopeKey, $this->rootFolderId), 403);
        $this->assertUnderRoot($this->currentFolder);
        parent::loadFolders();
    }

    public function startRename(?string $type = null, ?int $id = null): void
    {
        if ($type === 'file' && $id !== null) {
            $this->assertMediaIds([$id]);
        }
        parent::startRename($type, $id);
    }

    public function saveRename(): void
    {
        if ($this->renamingType !== 'folder' && $this->renamingId !== null) {
            $this->assertMediaIds([$this->renamingId]);
        }
        parent::saveRename();
    }

    public function showInfo(?string $type = null, ?int $id = null): void
    {
        if ($type === 'file' && $id !== null) {
            $this->assertMediaIds([$id]);
        }
        parent::showInfo($type, $id);
    }

    protected function writeClipboard(string $mode, ?int $folderId, ?int $fileId): void
    {
        $this->assertMediaIds($fileId !== null ? [$fileId] : $this->selectedFiles);
        parent::writeClipboard($mode, $folderId, $fileId);
    }

    public function pasteClipboard(): void
    {
        $this->assertMediaIds((array) session($this->clipboardKey().'.files', []));
        parent::pasteClipboard();
    }

    public function moveItemsToFolder(mixed $targetFolderId, mixed $folderIds = [], mixed $fileIds = []): void
    {
        $this->assertMediaIds((array) $fileIds);
        parent::moveItemsToFolder($targetFolderId, $folderIds, $fileIds);
    }

    public function copyItemsToFolder(mixed $targetFolderId, mixed $folderIds = [], mixed $fileIds = []): void
    {
        $this->assertMediaIds((array) $fileIds);
        parent::copyItemsToFolder($targetFolderId, $folderIds, $fileIds);
    }

    protected function duplicateMedia(Media $media, Folder $target): void
    {
        abort_unless(OperationsFileStorage::containsMedia($media), 403);
        parent::duplicateMedia($media, $target);
    }

    public function deleteItems(): void
    {
        $this->assertMediaIds($this->selectedFiles);
        parent::deleteItems();
    }

    protected function deleteFolderRecursive(Folder $folder): void
    {
        foreach ($folder->getMedia(config('filament-file-explorer.collection')) as $media) {
            abort_unless(OperationsFileStorage::containsMedia($media), 403);
        }
        parent::deleteFolderRecursive($folder);
    }

    /** @param list<int> $ids */
    private function assertMediaIds(array $ids): void
    {
        foreach ($ids as $id) {
            abort_unless(OperationsFileStorage::containsMedia(Media::query()->findOrFail($id)), 403);
        }
    }
}
