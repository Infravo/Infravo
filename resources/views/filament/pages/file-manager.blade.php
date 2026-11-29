<x-filament-panels::page>
    <livewire:filament-file-explorer.file-explorer
        :scope-key="\App\OperationsFileStorage::SCOPE"
        :root-folder-id="$rootFolderId"
        :key="'operations-files-'.$rootFolderId"
    />
</x-filament-panels::page>
