@php
$documents = \App\DocumentAccess::query(\App\Models\DocumentApproval::query(), auth()->user())
    ->where('procurement_request_id', $getRecord()->id)->latest()->get();
@endphp
<div class="space-y-3">
@forelse ($documents as $document)
    <a class="flex flex-wrap justify-between gap-2 rounded-lg bg-gray-100 p-3 dark:bg-gray-800" href="{{ \App\Filament\Resources\DocumentApprovals\DocumentApprovalResource::getUrl('view', ['record' => $document]) }}">
        <span><strong>{{ __(\App\Models\DocumentApproval::TYPES[$document->type] ?? $document->type) }} · {{ $document->reference }}</strong><span class="ml-2 text-sm text-gray-500">{{ $document->supplier_name }}</span></span>
        <span class="text-sm">{{ __(\App\Models\DocumentApproval::STATUSES[$document->status] ?? $document->status) }}</span>
    </a>
@empty
    <p class="text-sm text-gray-500">{{ __('No linked quotes or invoices yet.') }}</p>
@endforelse
</div>
