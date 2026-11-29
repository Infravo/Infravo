<div class="space-y-2">
    @forelse ($getRecord()->budget_allocations ?? [] as $allocation)
        @php($line = \App\Models\BudgetLine::with('budget')->find($allocation['budget_line_id']))
        @if ($line && \Illuminate\Support\Facades\Gate::allows('view', $line))
            <div class="flex items-center justify-between gap-3 text-sm">
                <span>{{ $line->budget->year }} · {{ $line->name }}</span>
                <strong>{{ \App\Eur::format($allocation['amount_cents']) }}</strong>
            </div>
        @endif
    @empty
        <span class="text-sm text-gray-500">{{ __('No budget assignment') }}</span>
    @endforelse
</div>
