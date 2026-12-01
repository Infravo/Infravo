<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $handover->number }} · {{ __('Handover protocol') }}</title>
    <style>
        @page { margin: 40px 50px 70px 50px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; color: #18181b; line-height: 1.4; }
        table { border-collapse: collapse; width: 100%; }
        .muted { color: #71717a; }
        .head td { vertical-align: top; padding: 0; }
        .head .right { text-align: right; }
        h1 { font-size: 18pt; margin: 0; }
        .kind { font-size: 11pt; margin-top: 2px; }
        .rule { border: 0; border-top: 3px solid {{ $accent }}; margin: 14px 0 14px 0; }
        .facts td { padding: 2px 0; vertical-align: top; }
        .facts .label { width: 105px; color: #71717a; }
        h2 { font-size: 10pt; margin: 16px 0 6px 0; }
        .devices { margin-top: 4px; }
        .devices th { background: #eeeef0; text-align: left; font-size: 8pt; padding: 5px 5px; }
        .devices td { padding: 5px 5px; border-bottom: 0.5px solid #d4d4d8; vertical-align: top; }
        .devices thead { display: table-header-group; }
        .devices tr { page-break-inside: avoid; }
        .text { margin: 0 0 4px 0; white-space: pre-line; }
        .sign { margin-top: 28px; page-break-inside: avoid; }
        .sign td { width: 46%; vertical-align: bottom; padding: 0; }
        .sign .gap { width: 8%; }
        .sign .line { border-top: 0.8px solid #18181b; padding-top: 4px; }
        .sign .place { padding-bottom: 48px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                @if ($logo)
                    <img src="{{ $logo['uri'] }}" alt="{{ $organization }}" style="height: 34px; width: {{ round(34 * $logo['ratio'], 1) }}px;">
                    @if ($appName)
                        <div style="margin-top: 3px; font-size: 8pt; color: #71717a;">{{ $appName }}</div>
                    @endif
                @else
                    <strong style="font-size: 12pt;">{{ $organization }}</strong>
                @endif
            </td>
            <td class="right">
                <strong>{{ $organization }}</strong><br>
                <span class="muted">{{ $handover->number }}</span>
            </td>
        </tr>
    </table>
    <hr class="rule">
    <h1>{{ __('Handover protocol') }}</h1>
    <div class="kind muted">{{ __(\App\Models\DeviceHandover::KINDS[$handover->kind] ?? $handover->kind) }}</div>

    <table class="facts" style="margin-top: 12px;">
        <tr><td class="label">{{ __('Staff member') }}</td><td><strong>{{ $handover->recipient_name }}</strong></td></tr>
        @if ($handover->user?->email)
            <tr><td class="label">{{ __('E-mail') }}</td><td><strong>{{ $handover->user->email }}</strong></td></tr>
        @endif
        <tr><td class="label">{{ __('Date') }}</td><td><strong>{{ \App\Locales::date($handover->handed_over_on) }}</strong></td></tr>
        @if ($handover->createdBy)
            <tr><td class="label">{{ __('Created by') }}</td><td><strong>{{ $handover->createdBy->name }}</strong></td></tr>
        @endif
    </table>

    <h2>{{ $handover->kind === 'issue' ? __('Issued devices') : __('Returned devices') }}</h2>
    <table class="devices">
        <thead>
            <tr><th style="width: 7%;">{{ __('Item no.') }}</th><th style="width: 16%;">{{ __('Inventory no.') }}</th><th style="width: 30%;">{{ __('Device') }}</th><th style="width: 22%;">{{ __('Serial number') }}</th><th>{{ __('Accessories') }}</th></tr>
        </thead>
        <tbody>
            @forelse ($handover->assets as $asset)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $asset->asset_tag }}</td>
                    <td>{{ trim($asset->name.' '.trim(($asset->manufacturer ?? '').' '.($asset->model ?? ''))) }}</td>
                    <td>{{ $asset->serial_number ?: '—' }}</td>
                    <td>{{ $asset->included_accessories ?: '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">{{ __('No devices recorded.') }}</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>{{ __('Confirmation') }}</h2>
    <p class="text">{{ $handover->kind === 'issue' ? __('The employee confirms having received the devices listed above complete and in working order. The devices must be handled with care, used for business purposes only and in line with the applicable IT policies. Loss, damage or theft must be reported to IT immediately.') : __('IT confirms having received the devices listed above back from the employee. Completeness and condition are checked on return; any defects found are recorded in the "Remarks" field. With the return, the employee\'s responsibility for these devices ends.') }}</p>

    @if ($extraText !== '')
        <h2>{{ __('Additional notes') }}</h2>
        <p class="text">{{ $extraText }}</p>
    @endif
    @if (filled($handover->note))
        <h2>{{ __('Remarks') }}</h2>
        <p class="text">{{ $handover->note }}</p>
    @endif

    <table class="sign">
        <tr>
            <td colspan="3" class="place"><span class="muted">{{ __('Place, date:') }}</span> <span style="display: inline-block; width: 230px; border-bottom: 0.8px solid #18181b;">&nbsp;</span></td>
        </tr>
        <tr>
            <td class="line"><strong>{{ __('Signature employee') }}</strong><br><span class="muted">{{ $handover->recipient_name }}</span></td>
            <td class="gap"></td>
            <td class="line"><strong>{{ __('Signature IT') }}</strong><br><span class="muted">{{ $handover->createdBy?->name }}</span></td>
        </tr>
    </table>
</body>
</html>
