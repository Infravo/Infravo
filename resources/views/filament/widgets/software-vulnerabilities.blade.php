<x-filament-widgets::widget>
    <section class="fi-fdw-card ops-card ops-deadlines" aria-labelledby="vulnerabilities-heading-{{ $this->getId() }}">
        <header class="ops-card-head"><div><h2 id="vulnerabilities-heading-{{ $this->getId() }}">{{ $heading }}</h2><p>{{ $headingDescription }}</p></div><span class="ops-header-icon"><x-filament::icon icon="heroicon-o-shield-exclamation" /></span></header>
        @if ($hasData)
            <ul class="ops-deadline-list">
                @foreach ($items as $item)
                    <li><a href="{{ $item->getUrl() }}"><span class="ops-deadline-marker" data-tone="{{ $item->getBadgeColor() === 'danger' ? 'rose' : 'amber' }}"></span><span class="ops-deadline-body"><strong>{{ $item->getTitle() }}</strong><span>{{ $item->getDescription() }}</span><small>{{ $item->getMeta() }}</small></span><span class="ops-badge" data-tone="{{ $item->getBadgeColor() === 'danger' ? 'rose' : 'amber' }}">{{ $item->getBadge() }}</span></a></li>
                @endforeach
            </ul>
        @else
            <div class="ops-empty"><x-filament::icon :icon="$emptyStateIcon" /><h3>{{ $emptyStateHeading }}</h3><p>{{ $emptyStateDescription }}</p></div>
        @endif
        <footer class="ops-card-foot">{{ $this->viewAllAction }}</footer>
    </section>
</x-filament-widgets::widget>
