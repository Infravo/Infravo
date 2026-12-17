@use('App\Locales')

@extends('website.layout')

@section('content')
    <div class="guide">
        <a class="flat text-link" href="index.html">
            {{ svg('heroicon-o-arrow-left', 'icon') }} {{ __('Back to overview') }}
        </a>
        <section class="setup">
            <div class="startcopy">
                <p class="kicker">{{ __('Self-hosting') }}</p>
                <h1>{{ __('Install Infravo') }}<span class="mark">.</span></h1>
                <p class="req">
                    {{ __('The installer sets up Infravo, the database and background services on your Linux server.') }}
                </p>
            </div>
            <img class="blueprint" src="{{ $root }}assets/stack.svg" alt="" width="510" height="360">
        </section>

        <div class="guide-body">
            <aside>
                <h2>{{ __('Requirements') }}</h2>
                <ul>
                    @foreach ([
                        __('Linux server with sudo access'),
                        __('Docker 24 or later'),
                        __('Docker Compose v2'),
                        __('At least :ram GB of RAM', ['ram' => Locales::number(4)]),
                        __(':disk GB of free disk space', ['disk' => Locales::number(10)]),
                    ] as $requirement)
                        <li>{{ svg('heroicon-o-check', 'icon') }} {{ $requirement }}</li>
                    @endforeach
                </ul>
                <a class="flat text-link" href="{{ $repository }}/wiki/{{ $locale === 'de' ? 'Update-Kanaele-und-Offline-Betrieb-de' : 'Update-Channels-and-Offline-Operation' }}">
                    {{ __('Offline installation') }} {{ svg('heroicon-o-arrow-up-right', 'icon external') }}
                </a>
            </aside>

            <ol class="steps">
                <li>
                    <h2>{{ __('Start the installer') }}</h2>
                    <p>
                        {{ __('Run the command in a terminal on the server.') }}
                        {{ __('It downloads a script and runs it with administrator privileges.') }}
                    </p>
                    <div class="command">
                        <code id="command">curl -fsSL https://get.infravo.de | sudo sh</code>
                        <button type="button" class="copy-command" hidden aria-label="{{ __('Copy installation command') }}"
                                data-success="{{ __('Copied') }}" data-error="{{ __('Command selected for manual copying') }}">
                            {{ svg('heroicon-o-clipboard-document', 'icon') }}
                        </button>
                    </div>
                    <div class="command-info">
                        <a class="flat text-link" href="{{ $repository }}/blob/main/install.sh">
                            {{ __('Review installer source') }} {{ svg('heroicon-o-arrow-up-right', 'icon external') }}
                        </a>
                        <span role="status"></span>
                    </div>
                </li>
                <li>
                    <h2>{{ __('Configure the domain and HTTPS') }}</h2>
                    <p>
                        {{ __('Enter the domain that your team will use to access Infravo.') }}
                        {{ __('Choose Caddy to handle HTTPS or use your existing reverse proxy.') }}
                    </p>
                </li>
                <li>
                    <h2>{{ __('Sign in for the first time') }}</h2>
                    <p>
                        {{ __('Open :path on your domain and sign in with the administrator account created during setup.', ['path' => '/app']) }}
                        {{ __('The employee portal is available at :path.', ['path' => '/support']) }}
                    </p>
                    <a class="btn primary" href="{{ $repository }}/wiki/{{ $locale === 'de' ? 'Installation-de' : 'Installation' }}">
                        {{ __('Full installation guide') }} {{ svg('heroicon-o-arrow-up-right', 'icon external') }}
                    </a>
                </li>
            </ol>
        </div>
    </div>
@endsection
