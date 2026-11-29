<section class="infravo-task-comments" aria-labelledby="{{ $this->getId() }}-comments-heading">
    <h3 id="{{ $this->getId() }}-comments-heading" class="font-semibold">{{ __('Comments') }}</h3>

    @if ($canComment)
        <div class="infravo-task-comment-compose">
            <div class="infravo-task-comment-editor">{{ $this->form }}</div>
            <div class="infravo-task-comment-submit">
                <x-filament::button type="button" size="sm" x-on:pointerdown="$el.focus()" wire:click="addComment" wire:loading.attr="disabled" wire:target="addComment">
                    {{ __('Post comment') }}
                </x-filament::button>
            </div>
        </div>
    @endif

    <ol class="infravo-task-comment-list" aria-label="{{ __('Previous comments') }}" aria-live="polite">
        @forelse ($comments as $comment)
            <li wire:key="task-comment-{{ $comment->id }}" class="infravo-task-comment">
                <x-filament::avatar :src="$comment->authorAvatarUrl()" alt="" size="sm" loading="lazy" />
                <div class="infravo-task-comment-content">
                    <div class="infravo-task-comment-meta">
                        <span class="font-medium">{{ $comment->authorDisplayName() }}</span>
                        <time datetime="{{ $comment->created_at->toIso8601String() }}">{{ $comment->created_at->timezone('Europe/Berlin')->format(\App\Locales::dateTimeFormat()) }}</time>
                    </div>
                    @if ($comment->body_format === \App\Models\TaskComment::FORMAT_RICH)
                        <div class="infravo-task-comment-body fi-prose">{{ \Filament\Forms\Components\RichEditor\RichContentRenderer::make(\App\Models\TaskComment::sanitizeRichBody($comment->body)) }}</div>
                    @else
                        <p class="infravo-task-comment-body infravo-task-comment-plain">{{ $comment->body }}</p>
                    @endif
                </div>
            </li>
        @empty
            <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('No comments yet.') }}</li>
        @endforelse
    </ol>

    @if ($hasMore)
        <x-filament::button type="button" size="sm" color="gray" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">
            {{ __('Load older comments') }}
        </x-filament::button>
    @endif
</section>
