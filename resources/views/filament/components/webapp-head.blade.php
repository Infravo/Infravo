@php($settings = app(\App\ApplicationSettings::class))
<link rel="manifest" href="{{ route('webapp.manifest', ['panel' => $panel]) }}" />
<meta name="theme-color" content="{{ $settings->webAppThemeColor() }}" />
<link rel="apple-touch-icon" href="{{ $settings->webAppIconUrl(180) }}" />
<meta name="apple-mobile-web-app-capable" content="yes" />
<meta name="mobile-web-app-capable" content="yes" />
<meta name="apple-mobile-web-app-title" content="{{ \App\Http\Controllers\WebAppManifestController::manifest($panel)['short_name'] }}" />
