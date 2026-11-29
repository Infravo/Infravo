@props(['muted' => false, 'size' => 15, 'bold' => false, 'color' => null])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
<td style="padding:0 0 16px 0;font-family:'Segoe UI', Arial, Helvetica, sans-serif;font-size:{{ $size }}px;line-height:{{ (int) round($size * 1.6) }}px;mso-line-height-rule:exactly;color:{{ $color ?? ($muted ? '#71717a' : '#27272a') }};{{ $bold ? 'font-weight:bold;' : '' }}">{{ $slot }}</td>
</tr>
</table>
