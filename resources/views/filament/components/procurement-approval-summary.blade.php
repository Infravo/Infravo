@php($procurement = $getState())
@if($procurement)
<div class="space-y-4">
    <p class="font-semibold">{{ $procurement->title }} · {{ __(':amount net', ['amount' => \App\Eur::format($procurement->total_cents)]) }}</p>
    <p>{{ $procurement->justification }}</p>
    <p>{{ __('Required by: :date', ['date' => \App\Locales::date($procurement->required_date)]) }}</p>
    <ul class="space-y-2">
        @foreach($procurement->items as $item)
            <li>{{ $item->quantity }} {{ $item->unit }} · {{ $item->description }} · {{ __(':amount net', ['amount' => \App\Eur::format($item->line_total_cents)]) }}{{ $item->vendor_name ? ' · '.$item->vendor_name : '' }}</li>
        @endforeach
    </ul>
</div>
@endif
