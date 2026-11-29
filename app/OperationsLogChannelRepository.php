<?php

namespace App;

use Illuminate\Support\Collection;
use LaBoiteACode\FilamentLogsExplorer\Data\LogFile;
use LaBoiteACode\FilamentLogsExplorer\Support\LogChannelRepository;

class OperationsLogChannelRepository extends LogChannelRepository
{
    public function channels(): Collection
    {
        abort_unless(auth()->user()?->hasRole('super_admin') ?? false, 403);

        return parent::channels();
    }

    public function find(string $id): ?LogFile
    {
        $file = parent::find($id);

        return $file !== null && $this->isAllowedPath($file->path) ? $file : null;
    }

    /** @param array<string, mixed> $config
     * @return list<string>
     */
    protected function pathsForChannel(array $config): array
    {
        if (! in_array($config['driver'] ?? null, ['single', 'daily'], true)) {
            return [];
        }

        return array_values(array_filter(parent::pathsForChannel($config), $this->isAllowedPath(...)));
    }

    private function isAllowedPath(string $path): bool
    {
        $directory = realpath($this->logDirectory ?? storage_path('logs'));
        $real = realpath($path);

        return $directory !== false && $real !== false && dirname($real) === $directory
            && preg_match('/\Alaravel(?:-\d{4}-\d{2}-\d{2})?\.log\z/', basename($real)) === 1;
    }
}
