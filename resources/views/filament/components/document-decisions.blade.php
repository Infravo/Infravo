@php($document = $getRecord())
<div class="space-y-4">
    <div class="rounded-lg bg-gray-100 p-4 dark:bg-gray-800">
        <p class="font-semibold">{{ $document->reviewer_name ? __('IT review completed') : __('IT review pending') }}</p>
        @if ($document->reviewer_name)<p class="mt-1 text-sm text-gray-500">{{ $document->reviewer_name }} · {{ $document->reviewed_at->timezone(config('documents.timezone'))->format(\App\Locales::dateTimeFormat()) }}</p>@endif
        @if ($document->it_note)<p class="mt-2 whitespace-pre-line text-sm">{{ $document->it_note }}</p>@endif
    </div>
    @forelse ($document->decisions()->latest('id')->get() as $decision)
        <article class="rounded-lg bg-gray-100 p-4 dark:bg-gray-800">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-semibold">{{ __(\App\Models\DocumentApproval::STATUSES[$decision->outcome] ?? $decision->outcome) }} · {{ $decision->actor_name }}</p>
                <span class="text-xs text-gray-500">{{ $decision->created_at->timezone(config('documents.timezone'))->format(\App\Locales::dateTimeFormat()) }}</span>
            </div>
            <p class="mt-1 text-sm text-gray-500">{{ __('Revision :revision', ['revision' => $decision->revision]) }} · {{ __(':amount net', ['amount' => \App\Eur::format($decision->snapshot['net_cents'])]) }}</p>
            @if ($decision->reason)<p class="mt-2 whitespace-pre-line text-sm">{{ $decision->reason }}</p>@endif
            <a class="mt-2 inline-block text-sm font-semibold text-primary-600" target="_blank" rel="noopener" href="{{ route('infravo.documents.sheet', ['document' => $document, 'decision' => $decision]) }}">{{ __('Open approval record') }}</a>
        </article>
    @empty
        <p class="text-sm text-gray-500">{{ __('No approval decision yet.') }}</p>
    @endforelse
</div>
