<div class="space-y-4">
@forelse ($getRecord()->comments()->latest('id')->limit(100)->get() as $comment)
    <article class="flex items-start gap-3">
        <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary-100 text-sm font-semibold text-primary-700">{{ mb_strtoupper(mb_substr($comment->author_name, 0, 1)) }}</span>
        <div class="min-w-0 flex-1 rounded-xl bg-gray-100 p-3 dark:bg-gray-800">
            <p class="text-sm font-semibold">{{ $comment->author_name }} <span class="ml-2 text-xs font-normal text-gray-500">{{ $comment->created_at->timezone(config('documents.timezone'))->format(\App\Locales::dateTimeFormat()) }}</span></p>
            <p class="mt-2 whitespace-pre-line break-words text-sm">{{ $comment->body }}</p>
        </div>
    </article>
@empty
    <p class="text-sm text-gray-500">{{ __('No comments yet. Use "Comment" to add a query.') }}</p>
@endforelse
</div>
