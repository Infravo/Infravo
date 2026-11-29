<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ __('Approval record :number', ['number' => $document->number]) }}</title>
<style>
body{font:15px/1.65 Arial,Helvetica,sans-serif;color:#27272a;background:#f4f4f5;margin:0;padding:40px 20px}main{max-width:800px;margin:auto;background:white;border-radius:16px;padding:44px}header{border-bottom:3px solid #2563eb;padding-bottom:20px}.brand{font-size:27px;font-weight:700;letter-spacing:-1px;color:#18181b}h1{font-size:26px;margin:20px 0 0}h2{font-size:17px;margin:28px 0 12px}table{border-collapse:collapse;width:100%}th,td{padding:9px 0;border-bottom:1px solid #e4e4e7;text-align:left;vertical-align:top}th{width:38%;font-weight:600;color:#52525b}code{font-size:11px;overflow-wrap:anywhere}.muted{color:#71717a;font-size:13px}.notice{padding:16px;background:#eff6ff;border-radius:10px;margin:20px 0}button{background:#2563eb;color:white;border:0;padding:12px 20px;border-radius:8px;font-weight:bold;cursor:pointer}.reason{white-space:pre-wrap;overflow-wrap:anywhere}@media print{body{padding:0;background:white}main{max-width:none;border-radius:0;padding:10mm}.no-print{display:none}tr{break-inside:avoid}h2{break-after:avoid}}
</style></head>
<body><main>
<header><span class="brand">{{ app(\App\ApplicationSettings::class)->name() }}</span><h1>{{ __('Internal approval record') }}</h1><p class="muted">{{ $document->number }} · {{ __('Record :id', ['id' => $decision->id]) }} · {{ __('Revision :revision', ['revision' => $decision->revision]) }}</p></header>
@if ($document->revision !== $decision->revision)
<div class="notice">{{ __('Historical record: the document was revised after this decision. This decision applies only to the revision documented below.') }}</div>
@endif
<h2>{{ __('Document') }}</h2>
<table>
@foreach (['title' => 'Designation', 'supplier_name' => 'Provider', 'reference' => 'Document number', 'cost_center' => 'Cost center'] as $key => $label)
<tr><th>{{ __($label) }}</th><td>{{ $decision->snapshot[$key] }}</td></tr>
@endforeach
<tr><th>{{ __('Document kind') }}</th><td>{{ __(\App\Models\DocumentApproval::TYPES[$decision->snapshot['type']] ?? $decision->snapshot['type']) }}</td></tr>
<tr><th>{{ __('Net amount') }}</th><td>{{ \App\Eur::format($decision->snapshot['net_cents']) }}</td></tr>
<tr><th>{{ __('Gross amount') }}</th><td>{{ \App\Eur::format($decision->snapshot['gross_cents']) }}</td></tr>

@foreach (['issued_on' => 'Document date', 'valid_until' => 'Quote valid until', 'payment_due_on' => 'Payment due date', 'discount_due_on' => 'Discount deadline'] as $key => $label)
@if (!empty($decision->snapshot[$key]))<tr><th>{{ __($label) }}</th><td>{{ \App\Locales::date(\Carbon\Carbon::parse($decision->snapshot[$key])) }}</td></tr>@endif
@endforeach
<tr><th>{{ __('Original version') }}</th><td>{{ $document->versions()->whereKey($decision->document_version_id)->value('number') }}</td></tr>
<tr><th>{{ __('SHA-256 of the original') }}</th><td><code>{{ $decision->snapshot['sha256'] }}</code></td></tr>
</table>
@if (!empty($decision->snapshot['budget_allocations']))
<h2>{{ __('Budget assignment') }}</h2><table>
@foreach ($decision->snapshot['budget_allocations'] as $allocation)
<tr><th>{{ __('Budget line #:id', ['id' => $allocation['budget_line_id']]) }}</th><td>{{ \App\Eur::format($allocation['amount_cents']) }} @if ($allocation['contract_charge_id']) · {{ __('Contract period #:id', ['id' => $allocation['contract_charge_id']]) }} @endif</td></tr>
@endforeach
<tr><th>{{ __('Service date') }}</th><td>{{ $decision->snapshot['service_on'] }}</td></tr>
</table>
@endif
@if (($decision->snapshot['source_currency'] ?? 'EUR') !== 'EUR')
<p>{{ __('Original currency: :currency · Net :net · Gross :gross · EUR rate :rate', ['currency' => $decision->snapshot['source_currency'], 'net' => \App\Eur::decimal($decision->snapshot['source_net_cents']), 'gross' => \App\Eur::decimal($decision->snapshot['source_gross_cents']), 'rate' => $decision->snapshot['exchange_rate']]) }}</p>
@endif
<h2>{{ __('IT review') }}</h2>
<table><tr><th>{{ __('Reviewed by') }}</th><td>{{ $decision->snapshot['reviewer_name'] }}</td></tr>
<tr><th>{{ __('Timestamp') }}</th><td>{{ \Carbon\Carbon::parse($decision->snapshot['reviewed_at'])->timezone(config('documents.timezone'))->format(\App\Locales::dateTimeSecondsFormat().' T') }}</td></tr></table>
@if ($decision->snapshot['it_note'])<p class="reason">{{ $decision->snapshot['it_note'] }}</p>@endif
<h2>{{ __('Management decision') }}</h2>
<table>
<tr><th>{{ __('Outcome') }}</th><td><strong>{{ __(\App\Models\DocumentApproval::STATUSES[$decision->outcome] ?? $decision->outcome) }}</strong></td></tr>
<tr><th>{{ __('Decided by') }}</th><td>{{ $decision->actor_name }}</td></tr>
<tr><th>{{ __('Timestamp') }}</th><td>{{ $decision->created_at->timezone(config('documents.timezone'))->format(\App\Locales::dateTimeSecondsFormat().' T') }}</td></tr>
<tr><th>{{ __('Job title at the time') }}</th><td>{{ $decision->authority['job_title_name'] }}</td></tr>
<tr><th>{{ __('Net limit at the time') }}</th><td>{{ \App\Eur::format($decision->authority['limit_cents']) }}</td></tr>
<tr><th>{{ __('Revision fingerprint') }}</th><td><code>{{ $decision->fingerprint }}</code></td></tr>
</table>
@if ($decision->reason)<p class="reason">{{ $decision->reason }}</p>@endif
<p class="muted">{{ __('Traceable internal approval by the signed-in user account. The original document remains unchanged. This record does not contain a qualified electronic signature.') }}</p>
<p class="no-print"><button onclick="window.print()">{{ __('Print / save as PDF') }}</button></p>
</main></body></html>
