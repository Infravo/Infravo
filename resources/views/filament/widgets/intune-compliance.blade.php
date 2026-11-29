<x-filament-widgets::widget>
    <section class="fi-fdw-card ops-card ops-deadlines" aria-labelledby="compliance-heading-{{ $this->getId() }}">
        <header class="ops-card-head"><div><h2 id="compliance-heading-{{ $this->getId() }}">{{ $heading }}</h2><p>{{ $headingDescription }}</p></div><span class="ops-header-icon"><x-filament::icon icon="heroicon-o-shield-check" /></span></header>
        @if ($hasData)
            <ul class="ops-deadline-list">
                @foreach ($items as $item)
                    @php($tone = match ($item->getBadgeColor()) { 'danger' => 'rose', 'success' => 'green', default => 'amber' })
                    <li><a href="{{ $item->getUrl() }}"><span class="ops-deadline-marker" data-tone="{{ $tone }}"></span><span class="ops-deadline-body"><strong>{{ $item->getTitle() }}</strong><span>{{ $item->getDescription() }}</span><small>{{ $item->getMeta() }}</small></span><span class="ops-badge" data-tone="{{ $tone }}">{{ $item->getBadge() }}</span></a></li>
                @endforeach
            </ul>
        @else
            <div class="ops-empty"><x-filament::icon :icon="$emptyStateIcon" /><h3>{{ $emptyStateHeading }}</h3><p>{{ $emptyStateDescription }}</p></div>
        @endif
        <footer class="ops-card-foot">{{ $this->viewAllAction }}</footer>
    </section>
</x-filament-widgets::widget>
