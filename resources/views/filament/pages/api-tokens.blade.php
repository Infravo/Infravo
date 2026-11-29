<x-filament-panels::page>
    @unless ($apiEnabled)
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="warning" :heading="__('The API is not enabled')">
            {{ __('An administrator can enable the API under Settings → API & MCP. Until then, no tokens can be created or used.') }}
        </x-filament::section>
    @endunless

    @if ($plainToken)
        <x-filament::section icon="heroicon-o-key" icon-color="success" :heading="__('Your new token')">
            <p class="text-sm">{{ __('Copy the token now. For security reasons it will not be shown again.') }}</p>
            <div x-data="{ copied: false }" class="mt-3 flex flex-wrap items-center gap-3">
                <code class="break-all rounded-lg bg-gray-100 px-3 py-2 font-mono text-sm dark:bg-white/10" data-api-token>{{ $plainToken }}</code>
                <x-filament::button size="sm" color="gray" x-on:click="navigator.clipboard.writeText(@js($plainToken)).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                    <span x-show="!copied">{{ __('Copy') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span>
                </x-filament::button>
                <x-filament::button size="sm" color="gray" wire:click="dismissToken">{{ __('Close') }}</x-filament::button>
            </div>
        </x-filament::section>
    @endif

    <x-filament::section :heading="__('Usage')" collapsible collapsed>
        <div class="space-y-2 text-sm">
            <p>{!! __('REST API: :url, authentication with the header :header.', ['url' => '<code class="font-mono">'.e($apiUrl).'</code>', 'header' => '<code class="font-mono">Authorization: Bearer &lt;Token&gt;</code>']) !!}</p>
            <p>{!! __('MCP server (HTTP): :url, for example with :command.', ['url' => '<code class="font-mono">'.e($mcpUrl).'</code>', 'command' => '<code class="font-mono">claude mcp add --transport http infravo '.e($mcpUrl).' --header &quot;Authorization: Bearer &lt;Token&gt;&quot;</code>']) !!}</p>
            <p>{{ __('Your user\'s permissions always apply; every change is recorded in the audit log with the channel "API" or "MCP".') }}</p>
        </div>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
