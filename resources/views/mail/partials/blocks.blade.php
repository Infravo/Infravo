@foreach ($blocks as $block)
    @if (($block['type'] ?? '') === 'text')
        <x-mail.text>{!! nl2br(e($block['text'])) !!}</x-mail.text>
    @elseif ($block['type'] === 'card')
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 20px 0;">
            <tr>
                <td bgcolor="#f4f4f5" style="background-color:#f4f4f5;border:1px solid #e4e4e7;padding:16px 18px;font-family:'Segoe UI', Arial, Helvetica, sans-serif;font-size:14px;line-height:22px;color:#3f3f46;">
                    <strong style="color:#18181b;font-size:15px;">{{ $block['title'] }}</strong>
                    @if (! empty($block['subtitle']))
                        <br />{{ $block['subtitle'] }}
                    @endif
                    @if (! empty($block['text']))
                        <br /><span style="display:block;padding-top:8px;">{!! nl2br(e($block['text'])) !!}</span>
                    @endif
                    @if (! empty($block['rows']))
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:10px;">
                            @foreach ($block['rows'] as [$label, $value])
                                <tr>
                                    <td valign="top" style="padding:5px 12px 5px 0;border-top:1px solid #e4e4e7;font-family:'Segoe UI', Arial, Helvetica, sans-serif;font-size:14px;line-height:20px;color:#71717a;">{{ $label }}</td>
                                    <td valign="top" align="right" style="padding:5px 0;border-top:1px solid #e4e4e7;font-family:'Segoe UI', Arial, Helvetica, sans-serif;font-size:14px;line-height:20px;color:#18181b;font-weight:bold;">{{ $value }}</td>
                                </tr>
                            @endforeach
                        </table>
                    @endif
                </td>
            </tr>
        </table>
    @elseif ($block['type'] === 'items')
        @foreach ($block['items'] as $item)
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 10px 0;">
                <tr>
                    <td width="4" bgcolor="{{ $item['color'] ?? '#a1a1aa' }}" style="width:4px;background-color:{{ $item['color'] ?? '#a1a1aa' }};font-size:0;line-height:0;">&nbsp;</td>
                    <td bgcolor="#f4f4f5" style="background-color:#f4f4f5;padding:10px 14px;font-family:'Segoe UI', Arial, Helvetica, sans-serif;font-size:14px;line-height:21px;color:#3f3f46;">
                        <strong style="color:#18181b;font-size:15px;">
                            @if (! empty($item['url']))<a href="{{ $item['url'] }}" style="color:#18181b;text-decoration:underline;">{{ $item['title'] }}</a>@else{{ $item['title'] }}@endif
                        </strong>
                        @if (! empty($item['badge']))
                            <span style="color:{{ $item['color'] ?? '#52525b' }};font-weight:bold;"> · {{ $item['badge'] }}</span>
                        @endif
                        @if (! empty($item['meta']))
                            <br />{{ $item['meta'] }}
                        @endif
                        @if (! empty($item['text']))
                            <br /><span style="color:#71717a;">{{ $item['text'] }}</span>
                        @endif
                    </td>
                </tr>
            </table>
        @endforeach
        <div style="height:6px;line-height:6px;font-size:6px;mso-line-height-rule:exactly;">&nbsp;</div>
    @endif
@endforeach
