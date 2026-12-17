@php
    $englishUrl = $root.$filename;
    $germanUrl = $root.'de/'.$filename;
    $wiki = $repository.'/wiki/';
    $title = $page === 'home'
        ? __('Infravo – Self-hosted IT management')
        : __('Install Infravo on Linux');
    $description = $page === 'home'
        ? __('Manage devices, tickets and contracts with Infravo, the open source platform for IT teams.')
        : __('Set up Infravo on your own Linux server with Docker Compose, from system requirements to the first sign-in.');
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}" id="start">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    <meta name="color-scheme" content="light dark">
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    <link rel="alternate" hreflang="en" href="{{ $englishUrl }}">
    <link rel="alternate" hreflang="de" href="{{ $germanUrl }}">
    <link rel="alternate" hreflang="x-default" href="{{ $englishUrl }}">
    <link rel="icon" type="image/svg+xml" href="{{ $root }}assets/logo.svg">
    <link rel="preload" href="{{ $root }}assets/inter.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ $root }}assets/website.css">
    <script defer src="{{ $root }}assets/website.js"></script>
</head>
<body>
<a class="skip" href="#content">{{ __('Skip to content') }}</a>
<div class="shell">
    <header class="topline">
        <a class="brand" href="index.html" aria-label="{{ __('Infravo home') }}">
            <img class="wordmark light" src="{{ $root }}assets/wordmark-light.svg" alt="{{ __('Infravo') }}" width="430" height="104">
            <img class="wordmark dark" src="{{ $root }}assets/wordmark-dark.svg" alt="{{ __('Infravo') }}" width="430" height="104">
        </a>
        <nav id="nav" aria-label="{{ __('Main navigation') }}">
            <a href="{{ $page === 'home' ? '' : 'index.html' }}#features">{{ __('Features') }}</a>
            <a href="install.html" @if ($page === 'installation') aria-current="page" @endif>{{ __('Installation') }}</a>
            <a class="flat" href="{{ $wiki }}{{ $locale === 'de' ? 'Home-de' : 'Home' }}">
                {{ __('Documentation') }} {{ svg('heroicon-o-arrow-up-right', 'icon external') }}
            </a>
        </nav>
        <div class="end">
            <a class="language flat" href="{{ $alternate === 'de' ? $germanUrl : $englishUrl }}" lang="{{ $alternate }}"
               hreflang="{{ $alternate }}" aria-label="{{ \App\Locales::SUPPORTED[$alternate] }}">
                {{ svg('heroicon-o-globe-alt', 'icon') }} {{ strtoupper($alternate) }}
            </a>
            <button type="button" class="theme" hidden aria-label="{{ __('Dark mode') }}">
                {{ svg('heroicon-o-moon', 'icon light') }}
                {{ svg('heroicon-o-sun', 'icon dark') }}
            </button>
            <a class="btn outline" href="{{ $repository }}" aria-label="{{ __('Infravo on GitHub') }}">
                <svg aria-hidden="true" class="icon github" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path fill="currentColor" stroke="none" d="M12 .7a11.7 11.7 0 0 0-3.7 22.8c.58.1.8-.25.8-.56v-2.2c-3.25.71-3.94-1.38-3.94-1.38-.53-1.34-1.3-1.7-1.3-1.7-1.07-.73.08-.72.08-.72 1.18.08 1.8 1.21 1.8 1.21 1.04 1.79 2.73 1.27 3.4.97.1-.76.4-1.27.74-1.56-2.6-.3-5.33-1.3-5.33-5.78 0-1.28.46-2.32 1.2-3.14-.12-.3-.52-1.48.12-3.1 0 0 .99-.32 3.22 1.2a11.3 11.3 0 0 1 5.86 0c2.23-1.52 3.21-1.2 3.21-1.2.65 1.62.25 2.8.12 3.1a4.5 4.5 0 0 1 1.2 3.14c0 4.49-2.74 5.48-5.34 5.77.42.36.79 1.07.79 2.16v3.23c0 .31.21.67.8.56A11.7 11.7 0 0 0 12 .7Z"/>
                </svg>
                <span>{{ __('GitHub') }}</span>
            </a>
            <button type="button" class="burger" aria-controls="nav" aria-expanded="false" aria-label="{{ __('Menu') }}" hidden>
                {{ svg('heroicon-o-bars-2', 'icon') }}
            </button>
        </div>
    </header>
    <main id="content">
        @yield('content')
    </main>
    <footer>
        <a class="brand" href="index.html">
            <img class="wordmark light" src="{{ $root }}assets/wordmark-light.svg" alt="{{ __('Infravo') }}" width="430" height="104">
            <img class="wordmark dark" src="{{ $root }}assets/wordmark-dark.svg" alt="{{ __('Infravo') }}" width="430" height="104">
        </a>
        <div class="footlinks">
            <a href="{{ $repository }}/blob/main/LICENSE">{{ __('AGPL-3.0') }}</a>
            <a href="{{ $repository }}/releases">{{ __('Releases') }}</a>
            <a href="{{ $repository }}/issues">{{ __('Report an issue') }}</a>
            <a href="{{ $repository }}" class="flat">{{ __('GitHub') }} {{ svg('heroicon-o-arrow-up-right', 'icon external') }}</a>
        </div>
    </footer>
</div>
</body>
</html>
