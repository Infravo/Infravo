<x-mail.shell :message="$message ?? null" :preheader="$heading ?? ($subject ?? '')">
    @if (! empty($eyebrow))
        <x-mail.text :size="11" :bold="true" :color="app(\App\ApplicationSettings::class)->accentHex()">{{ mb_strtoupper($eyebrow) }}</x-mail.text>
    @endif
    @if (! empty($heading))
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
            <tr>
                <td style="padding:0 0 18px 0;font-family:'Segoe UI', Arial, Helvetica, sans-serif;font-size:24px;line-height:30px;mso-line-height-rule:exactly;font-weight:bold;color:#18181b;">{{ $heading }}</td>
            </tr>
        </table>
    @endif
    @if (! empty($greeting))
        <x-mail.text>{{ $greeting }}</x-mail.text>
    @endif
    @foreach ($intro ?? [] as $paragraph)
        <x-mail.text>{!! nl2br(e($paragraph)) !!}</x-mail.text>
    @endforeach
    @include('mail.partials.blocks', ['blocks' => $blocks ?? []])
    @if (! empty($actionText) && ! empty($actionUrl))
        <x-mail.button :url="$actionUrl" :label="$actionText" />
    @endif
    @foreach ($outro ?? [] as $paragraph)
        <x-mail.text :muted="true" :size="13">{!! nl2br(e($paragraph)) !!}</x-mail.text>
    @endforeach
</x-mail.shell>
