<section class="infravo-task-comments" aria-labelledby="{{ $this->getId() }}-comments-heading">
    <h3 id="{{ $this->getId() }}-comments-heading" class="font-semibold">{{ __('Replies and history') }}</h3>

    @if ($canComment)
        <div class="infravo-task-comment-compose">
            <div class="infravo-task-comment-editor">{{ $this->form }}</div>
            <div class="infravo-task-comment-submit">
                <x-filament::button type="button" size="sm" x-on:pointerdown="$el.focus()" wire:click="addComment" wire:loading.attr="disabled" wire:target="addComment">
                    {{ __('Send message') }}
                </x-filament::button>
            </div>
        </div>
    @endif

    <ol class="infravo-task-comment-list" aria-label="{{ __('Message history') }}" aria-live="polite">
        @forelse ($comments as $comment)
            <li wire:key="support-ticket-comment-{{ $comment->id }}" class="infravo-task-comment">
                <x-filament::avatar :src="$comment->authorAvatarUrl()" alt="" size="sm" loading="lazy" />
                <div class="infravo-task-comment-content">
                    <div class="infravo-task-comment-meta">
                        <span class="font-medium">{{ $comment->authorDisplayName() }}</span>
                        @if ($comment->is_agent)<x-filament::badge color="primary">{{ __('IT support') }}</x-filament::badge>@endif
                        <time datetime="{{ $comment->created_at->toIso8601String() }}">{{ $comment->created_at->timezone('Europe/Berlin')->format(\App\Locales::dateTimeFormat()) }}</time>
                    </div>
                    <div class="infravo-task-comment-body fi-prose">{{ \Filament\Forms\Components\RichEditor\RichContentRenderer::make(\App\Models\SupportTicketComment::sanitizeRichBody($comment->body)) }}</div>
                </div>
            </li>
        @empty
            <li class="text-sm text-gray-500 dark:text-gray-400">{{ __('No messages yet.') }}</li>
        @endforelse
    </ol>

    @if ($hasMore)
        <x-filament::button type="button" size="sm" color="gray" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore">
            {{ __('Load older messages') }}
        </x-filament::button>
    @endif
</section>
