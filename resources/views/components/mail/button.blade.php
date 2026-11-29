@props(['url', 'label'])
@php
    $settings = app(\App\ApplicationSettings::class);
    $accent = $settings->accentHex();
    $textColor = $settings->accentContrast();
    $width = max(190, min(440, 44 + (int) round(mb_strlen((string) $label) * 9.5)));
    $font = "'Segoe UI', Arial, Helvetica, sans-serif";
@endphp
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:4px 0 20px 0;">
<tr>
<td align="center" bgcolor="{{ $accent }}" style="background-color:{{ $accent }};">
<!--[if mso]>
<v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="{{ $url }}" style="height:46px;v-text-anchor:middle;width:{{ $width }}px;" arcsize="10%" stroke="f" fillcolor="{{ $accent }}">
<w:anchorlock/>
<center style="color:{{ $textColor }};font-family:{!! $font !!};font-size:15px;font-weight:bold;">{{ $label }}</center>
</v:roundrect>
<![endif]-->
<!--[if !mso]><!-- -->
<a href="{{ $url }}" target="_blank" style="display:inline-block;width:{{ $width }}px;background-color:{{ $accent }};color:{{ $textColor }};font-family:{!! $font !!};font-size:15px;font-weight:bold;line-height:46px;text-align:center;text-decoration:none;border-radius:4px;-webkit-text-size-adjust:none;">{{ $label }}</a>
<!--<![endif]-->
</td>
</tr>
</table>
