<ul class="space-y-1 text-sm" role="list">
    @foreach ($variables as $name => $description)
        <li><code class="rounded bg-gray-100 px-1.5 py-0.5 text-xs dark:bg-white/10">&#123;&#123; {{ $name }} &#125;&#125;</code> <span class="text-gray-600 dark:text-gray-400">{{ $description }}</span></li>
    @endforeach
</ul>
