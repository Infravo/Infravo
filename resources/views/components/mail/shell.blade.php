@props(['message' => null, 'preheader' => ''])
@php
    $settings = app(\App\ApplicationSettings::class);
    $values = $settings->values();
    $accent = $settings->accentHex();
    $logo = app(\App\Services\Pdf\BrandLogo::class)->emailImage();
    $logoSrc = null;
    $logoWidth = 0;
    $logoHeight = 0;
    if ($logo) {
        $logoHeight = 40;
        $logoWidth = (int) round($logoHeight * $logo['ratio']);
        if ($logoWidth > 220) {
            $logoWidth = 220;
            $logoHeight = (int) round($logoWidth / $logo['ratio']);
        }
        $logoSrc = $message ? $message->embedData($logo['bytes'], $logo['name'], $logo['mime']) : 'data:'.$logo['mime'].';base64,'.base64_encode($logo['bytes']);
    }
    // E-mails follow the document header option: the app name as a small gray line below the logo.
    $nameBelowLogo = $logo && $values['show_app_name_documents'];
    // A custom app name without an own logo is the brand itself and stays next to the default logo.
    $showName = $logo && ! $nameBelowLogo && $settings->customBrand() && ! $settings->hasOwnLogo() && $values['show_app_name'];
    $organization = $values['organization_name'] ?: $settings->name();
    $font = "'Segoe UI', Arial, Helvetica, sans-serif";
@endphp
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office" lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="x-apple-disable-message-reformatting" />
<meta name="color-scheme" content="light" />
<meta name="supported-color-schemes" content="light" />
<!--[if mso]>
<xml><o:OfficeDocumentSettings><o:AllowPNG/><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml>
<![endif]-->
<title>{{ $settings->name() }}</title>
<style type="text/css">
body, table, td, a { -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%; }
table, td { mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
img { -ms-interpolation-mode: bicubic; border: 0; outline: none; text-decoration: none; }
body { margin: 0; padding: 0; width: 100% !important; }
@media only screen and (max-width: 620px) {
    .container { width: 100% !important; }
    .gutter { padding-left: 18px !important; padding-right: 18px !important; }
}
</style>
</head>
<body style="margin:0;padding:0;background-color:#f4f4f5;">
<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">{{ $preheader }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f4f4f5" style="background-color:#f4f4f5;width:100%;">
<tr>
<td align="center" style="padding:24px 8px;">
<!--[if mso]><table role="presentation" width="600" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" class="container" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;">
<tr>
<td class="gutter" bgcolor="#ffffff" style="background-color:#ffffff;padding:24px 32px 20px 32px;">
<table role="presentation" cellpadding="0" cellspacing="0" border="0">
<tr>
@if ($logoSrc)
<td valign="middle" style="padding:0;"><img src="{{ $logoSrc }}" alt="{{ $settings->name() }}" width="{{ $logoWidth }}" height="{{ $logoHeight }}" style="display:block;width:{{ $logoWidth }}px;height:{{ $logoHeight }}px;border:0;" />@if ($nameBelowLogo)<div style="padding-top:4px;font-family:{!! $font !!};font-size:13px;line-height:18px;font-weight:600;color:#71717a;">{{ $settings->name() }}</div>@endif</td>
@endif
@if (! $logoSrc || $showName)
<td valign="middle" style="padding:0 0 0 {{ $logoSrc ? 10 : 0 }}px;font-family:{!! $font !!};font-size:22px;line-height:28px;font-weight:bold;color:#18181b;">{{ $settings->name() }}</td>
@endif
</tr>
</table>
</td>
</tr>
<tr>
<td height="4" bgcolor="{{ $accent }}" style="height:4px;line-height:4px;font-size:4px;mso-line-height-rule:exactly;background-color:{{ $accent }};">&nbsp;</td>
</tr>
<tr>
<td class="gutter" bgcolor="#ffffff" style="background-color:#ffffff;padding:28px 32px 12px 32px;font-family:{!! $font !!};font-size:15px;line-height:24px;color:#27272a;">
{{ $slot }}
</td>
</tr>
<tr>
<td class="gutter" bgcolor="#ffffff" style="background-color:#ffffff;padding:8px 32px 28px 32px;font-family:{!! $font !!};font-size:15px;line-height:24px;color:#27272a;">
{{ \App\Mail\MailTemplates::signatureHtml() }}
</td>
</tr>
<tr>
<td class="gutter" style="padding:18px 32px 8px 32px;font-family:{!! $font !!};font-size:12px;line-height:18px;color:#71717a;text-align:center;">
&copy; {{ date('Y') }} {{ $organization }}<br />
{{ __('Automatic notification from :app.', ['app' => $settings->name()]) }}
@if (\App\Mail\MailTemplates::global('mail_footer_text'))
<br />{{ \App\Mail\MailTemplates::global('mail_footer_text') }}
@endif
@if ($values['support_email'])
<br />{{ __('Contact:') }} <a href="mailto:{{ $values['support_email'] }}" style="color:#52525b;">{{ $values['support_email'] }}</a>
@endif
</td>
</tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
</table>
</body>
</html>
