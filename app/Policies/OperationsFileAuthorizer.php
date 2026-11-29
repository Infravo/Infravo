<?php

namespace App\Policies;

use App\OperationsFileStorage;
use Ardavan\FilamentFileExplorer\Authorizers\AllowAllAuthorizer;
use Ardavan\FilamentFileExplorer\Models\Folder;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class OperationsFileAuthorizer extends AllowAllAuthorizer
{
    public function canAccess(string $scopeKey, int $rootFolderId): bool
    {
        return (auth()->user()?->hasRole('super_admin') ?? false)
            && $scopeKey === OperationsFileStorage::SCOPE
            && $rootFolderId === OperationsFileStorage::rootId();
    }

    public function abilities(string $scopeKey, int $rootFolderId): array
    {
        return array_fill_keys(array_keys(parent::abilities($scopeKey, $rootFolderId)), $this->canAccess($scopeKey, $rootFolderId));
    }

    public function mediaDeleteState(string $scopeKey, Media $media): array
    {
        return $this->deleteState($this->canAccess($scopeKey, OperationsFileStorage::rootId() ?? 0)
            && OperationsFileStorage::containsMedia($media));
    }

    public function folderDeleteState(string $scopeKey, Folder $folder): array
    {
        return $this->deleteState($this->canAccess($scopeKey, OperationsFileStorage::rootId() ?? 0)
            && OperationsFileStorage::containsFolder($folder)
            && $folder->id !== OperationsFileStorage::rootId());
    }

    /** @return array{allowed: bool, reason_code: ?string, reason: ?string, remaining_seconds: ?int, window_seconds: int} */
    private function deleteState(bool $allowed): array
    {
        return [
            'allowed' => $allowed,
            'reason_code' => $allowed ? null : 'protected',
            'reason' => $allowed ? null : __('This item may not be deleted.'),
            'remaining_seconds' => null,
            'window_seconds' => 0,
        ];
    }
}
