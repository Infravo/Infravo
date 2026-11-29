<?php

namespace App;

use Ardavan\FilamentFileExplorer\Models\Folder;
use Ardavan\FilamentFileExplorer\Support\FolderTree;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class OperationsFileStorage
{
    public const DISK = 'operations-files';

    /** Existing folder slug; retained so stored files remain accessible. */
    public const SCOPE = 'infravo-operations';

    public static function root(): Folder
    {
        return Folder::query()->firstOrCreate([
            'parent_id' => null,
            'slug' => self::SCOPE,
            'disk' => self::DISK,
        ], ['name' => __('Operating files')]);
    }

    public static function rootId(): ?int
    {
        return Folder::query()->whereNull('parent_id')->where('slug', self::SCOPE)
            ->where('disk', self::DISK)->value('id');
    }

    public static function containsFolder(Folder $folder): bool
    {
        $rootId = self::rootId();

        return $rootId !== null && app(FolderTree::class)->isUnderRoot($folder, $rootId);
    }

    public static function containsMedia(Media $media): bool
    {
        if ($media->model_type !== Folder::class || $media->disk !== self::DISK
            || $media->collection_name !== config('filament-file-explorer.collection')) {
            return false;
        }

        $folder = Folder::query()->find($media->model_id);

        return $folder instanceof Folder && self::containsFolder($folder);
    }
}
