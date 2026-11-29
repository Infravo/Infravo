<x-filament-panels::page>
    @if (\App\ApplicationSettings::canManage(auth()->user()))
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}
        @error('settings')
            <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
        @enderror
        <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="save">
            {{ __('Save settings') }}
        </x-filament::button>
    </form>
    @endif
</x-filament-panels::page>
