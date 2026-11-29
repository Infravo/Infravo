@php
    $invoice = $invoice ?? $getRecord();
    $mapping = $invoice->suggested_data['_extraction'] ?? null;
@endphp
@if (is_array($mapping) && in_array($invoice->status, ['review', 'converted'], true))
    <div class="space-y-3 text-sm" aria-label="{{ __('Field mapping review') }}">
        @if (($showWarnings ?? true) && ! empty($mapping['warnings']))
            <div class="rounded-lg bg-warning-50 p-3 text-warning-800 dark:bg-warning-500/10 dark:text-warning-200" role="status">
                <p class="font-medium">{{ __('Please check against the original') }}</p>
                <ul class="mt-1 list-disc space-y-1 ps-4">
                    @foreach ($mapping['warnings'] as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if (($showEvidence ?? true) && ! empty($mapping['evidence']))
            <details class="rounded-lg border border-gray-200 p-3 dark:border-gray-800">
                <summary class="cursor-pointer font-medium">{{ __('Text evidence from the local AI') }}</summary>
                <dl class="mt-3 space-y-3">
                    @foreach ($mapping['evidence'] as $field => $source)
                        <div>
                            <dt class="font-medium">{{ __(\App\InvoiceFieldMapper::LABELS[$field] ?? $field) }} · {{ $mapping['data'][$field] ?? '' }}</dt>
                            <dd class="mt-1 whitespace-pre-wrap break-words text-gray-500 dark:text-gray-400">{{ $source }}</dd>
                        </div>
                    @endforeach
                </dl>
            </details>
        @endif
    </div>
@endif
