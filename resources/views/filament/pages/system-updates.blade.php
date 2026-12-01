@php
    $running = ($job['state'] ?? null) === 'running';
    $berlin = fn ($date) => $date?->timezone('Europe/Berlin')->format(\App\Locales::dateTimeFormat());
    $backupAge = $backup['finished_at'] ?? null;
    $stateLabels = ['running' => __('Running'), 'succeeded' => __('Completed'), 'failed' => __('Failed')];
    $actionLabels = \App\Services\System\SystemUpdates::ACTIONS;
@endphp

<x-filament-panels::page>
    <div
        x-data="{
            url: @js($statusUrl),
            version: @js($installed),
            jobId: @js($job['id'] ?? null),
            state: @js($job['state'] ?? null),
            step: @js($job['step'] ?? ''),
            log: @js($log),
            unreachable: false,
            seenRunning: @js($running),
            expecting: false,
            expectUntil: 0,
            timer: null,
            init() { this.schedule() },
            schedule() {
                clearTimeout(this.timer)
                const fast = this.state === 'running' || (this.expecting && Date.now() < this.expectUntil) || this.unreachable
                this.timer = setTimeout(() => this.poll(), fast ? 2500 : 30000)
            },
            async poll() {
                try {
                    const response = await fetch(this.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                    if (!response.ok) throw new Error(String(response.status))
                    const data = await response.json()
                    const wasUnreachable = this.unreachable
                    this.unreachable = false
                    if (data.version !== this.version) { location.reload(); return }
                    const previous = this.state
                    this.state = data.job ? data.job.state : null
                    this.step = data.job ? data.job.step : ''
                    this.jobId = data.job ? data.job.id : null
                    this.log = data.log
                    if (this.state === 'running') this.seenRunning = true
                    if (this.seenRunning && this.state !== 'running' && (previous === 'running' || wasUnreachable)) { setTimeout(() => location.reload(), 1200); return }
                    this.$nextTick(() => { if (this.$refs.log) this.$refs.log.scrollTop = this.$refs.log.scrollHeight })
                } catch (error) {
                    this.unreachable = true
                    if (this.state === 'running' || this.expecting) this.seenRunning = true
                }
                this.schedule()
            },
        }"
        x-on:system-update-requested.window="expecting = true; expectUntil = Date.now() + 90000; seenRunning = true; schedule()"
        class="grid gap-6"
    >
        <div x-show="unreachable" x-cloak role="status" class="rounded-xl bg-warning-50 p-4 text-sm text-warning-800 ring-1 ring-warning-200 dark:bg-warning-400/10 dark:text-warning-200 dark:ring-warning-400/30">
            {{ __('Infravo is being updated or restarted. This page reloads automatically as soon as it is reachable again.') }}
        </div>

        @unless ($updaterAvailable)
            <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="warning" :heading="__('The updater is not set up')">
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    {{ __('Updates can only be started from the interface while the updater container is running. It is the only container with access to Docker and only runs jobs from a fixed list.') }}
                    {!! __('Set it up on the server with :enable, or keep running updates with :update.', ['enable' => '<code class="rounded bg-gray-100 px-1 py-0.5 dark:bg-white/10">infravo updater enable</code>', 'update' => '<code class="rounded bg-gray-100 px-1 py-0.5 dark:bg-white/10">infravo update</code>']) !!}
                </p>
            </x-filament::section>
        @endunless

        <x-filament::section :heading="__('Version')" icon="heroicon-o-cube">
            <dl class="grid gap-x-8 gap-y-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Installed') }}</dt>
                    <dd class="mt-1 font-semibold text-gray-950 dark:text-white" x-text="version">{{ $installed }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">PHP</dt>
                    <dd class="mt-1 font-semibold text-gray-950 dark:text-white">{{ $phpVersion }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Latest version') }}</dt>
                    <dd class="mt-1 flex flex-wrap items-center gap-2 font-semibold text-gray-950 dark:text-white">
                        @if ($status)
                            {{ $status['latest'] }}
                            @if ($status['available'])
                                <x-filament::badge color="success">{{ __('Update available') }}</x-filament::badge>
                            @else
                                <x-filament::badge color="gray">{{ __('Up to date') }}</x-filament::badge>
                            @endif
                        @else
                            <span class="font-normal text-gray-500">{{ __('Not checked yet') }}</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Last checked') }}</dt>
                    <dd class="mt-1 text-gray-950 dark:text-white">{{ $status ? $berlin($status['checked_at']) : '–' }}@if ($status) <span class="text-gray-500 dark:text-gray-400">· {{ $status['channel'] === 'beta' ? __('Channel beta (including pre-releases)') : __('Channel stable') }}</span>@endif</dd>
                </div>
            </dl>

            @if ($status && ! $checkIsFresh)
                <p class="mt-4 text-sm text-warning-700 dark:text-warning-300">{{ __('The last check is older than three days. The updater may not be able to reach the release source (check internet access, proxy or firewall).') }}</p>
            @endif

            @if ($status && $status['available'])
                <div class="mt-4 grid gap-2 text-sm text-gray-600 dark:text-gray-400">
                    @if ($status['php_version'])
                        <p>{{ __('The new version ships PHP :new (installed: :installed).', ['new' => $status['php_version'], 'installed' => $phpVersion]) }}</p>
                    @endif
                    @if ($status['breaking'])
                        <p class="font-medium text-warning-700 dark:text-warning-300">{{ __('This release contains changes that need attention. Please read the changelog before updating.') }}</p>
                    @endif
                    @if ($this->viewChangesAction->isVisible())
                        <p>{{ $this->viewChangesAction }}</p>
                    @elseif ($status['changelog_url'])
                        <p><a href="{{ $status['changelog_url'] }}" target="_blank" rel="noopener noreferrer" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ __('View changes in :version', ['version' => $status['latest']]) }}</a></p>
                    @endif
                </div>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('Backup')" icon="heroicon-o-archive-box">
            @if ($backup && $backup['result'] === 'ok')
                <p class="text-sm text-gray-950 dark:text-white">
                    {{ __('Last backup: :date · :size', ['date' => $berlin($backup['finished_at']), 'size' => $backup['size']]) }} ·
                    {{ $backup['encrypted'] ? __('encrypted') : __('not encrypted') }}
                </p>
                @if (! $backup['encrypted'])
                    <p class="mt-2 text-sm text-warning-700 dark:text-warning-300">{!! __('The backup contains all secrets of the installation. Set :key in the .env on the server to encrypt every backup, including those started here.', ['key' => '<code>INFRAVO_BACKUP_PASSPHRASE</code>']) !!}</p>
                @endif
                @if ($backupAge && $backupAge->lessThan(now()->subDays(2)))
                    <p class="mt-2 text-sm text-warning-700 dark:text-warning-300">{{ __('The last backup is older than two days.') }}</p>
                @endif
            @elseif ($backup)
                <p class="text-sm text-danger-600 dark:text-danger-400">{!! __('The last backup failed (:date). Details in the audit log and with :command.', ['date' => e($berlin($backup['finished_at'])), 'command' => '<code>infravo logs updater</code>']) !!}</p>
            @else
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No backup created yet.') }}</p>
            @endif
            @if ($canRollback && $lastUpdate)
                <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ __('The last update (:from → :to) can be undone with "Roll back to previous version". All changes since the update will be lost.', ['from' => $lastUpdate['from'], 'to' => $lastUpdate['to']]) }}</p>
            @endif
        </x-filament::section>

        <x-filament::section :heading="__('Last job')" icon="heroicon-o-clipboard-document-list">
            <template x-if="state === null">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No job has run yet.') }}</p>
            </template>
            <template x-if="state !== null">
                <div class="grid gap-3">
                    <div class="flex flex-wrap items-center gap-3 text-sm">
                        <span class="font-medium text-gray-950 dark:text-white">{{ $job ? __($actionLabels[$job['action']] ?? $job['action']).($job['version'] ? ' '.$job['version'] : '') : '' }}</span>
                        <span x-show="state === 'running'" class="inline-flex items-center gap-2 text-primary-600 dark:text-primary-400"><x-filament::loading-indicator class="size-4" /> <span x-text="step"></span></span>
                        <span x-show="state === 'succeeded'" class="text-success-600 dark:text-success-400">{{ __('Completed') }}</span>
                        <span x-show="state === 'failed'" class="text-danger-600 dark:text-danger-400">{{ __('Failed') }}</span>
                        @if ($job)
                            <span class="text-gray-500 dark:text-gray-400">{{ $berlin($job['started_at']) }}@if ($job['requested_by']) · {{ $job['requested_by'] }}@endif</span>
                        @endif
                    </div>
                    <pre x-ref="log" x-text="log" class="max-h-80 overflow-auto rounded-lg bg-gray-950 p-4 text-xs leading-5 text-gray-100"></pre>
                </div>
            </template>
        </x-filament::section>
    </div>
</x-filament-panels::page>
