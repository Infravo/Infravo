<?php

namespace App\Filament\Plugins;

use App\OperationsLogChannelRepository;
use LaBoiteACode\FilamentLogsExplorer\FilamentLogsExplorerPlugin;
use LaBoiteACode\FilamentLogsExplorer\Support\LogChannelRepository;

class LogsExplorerPlugin extends FilamentLogsExplorerPlugin
{
    /** The navigation label is an English key, translated when it is shown. */
    public function getNavigationLabel(): ?string
    {
        $label = parent::getNavigationLabel();

        return $label === null ? null : __($label);
    }

    public function makeChannelRepository(): LogChannelRepository
    {
        return new OperationsLogChannelRepository(
            channels: $this->getChannels(),
            excludeChannels: $this->getExcludeChannels(),
            expandStacks: $this->shouldExpandStacks(),
            discoverUntracked: false,
            logDirectory: $this->getLogDirectory() ?? storage_path('logs'),
            filesPerChannel: $this->getFilesPerChannel(),
        );
    }
}
