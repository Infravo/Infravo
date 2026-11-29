<?php

namespace App\Filament\Pages;

use App\OperationsFileStorage;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;
use UnitEnum;

class FileManager extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.file-manager';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static string|UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 100;

    #[Locked]
    public int $rootFolderId;

    public static function getNavigationLabel(): string
    {
        return __('Files');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Operating files');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole('super_admin') ?? false;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->rootFolderId = OperationsFileStorage::root()->id;
    }
}
