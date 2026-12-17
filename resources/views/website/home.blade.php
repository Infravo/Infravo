@use('App\Locales')

@extends('website.layout')

@section('content')
    <section class="hero" aria-labelledby="headline">
        <div class="copy">
            <p class="kicker">{{ __('Open source for IT teams') }}</p>
            <h1 id="headline">{{ __('Your IT.') }}<br><span class="accent-end">{{ __('Your server.') }}</span></h1>
            <p class="intro">
                {{ __('With Infravo, you manage devices, tickets and contracts in one place.') }}
                {{ __('You decide where your data lives.') }}
            </p>
            <div class="actions">
                <a class="btn primary" href="install.html">
                    {{ __('Install now') }} {{ svg('heroicon-o-arrow-right', 'icon') }}
                </a>
                <a class="flat" href="{{ $root }}assets/dashboard.png" id="open-dashboard">
                    {{ svg('heroicon-o-window', 'icon') }} {{ __('View dashboard') }}
                </a>
            </div>
        </div>
        <div class="visual">
            <img class="machine" src="{{ $root }}assets/server.svg" width="724" height="532" alt="" fetchpriority="high">
        </div>
    </section>

    <dialog id="dashboard" aria-labelledby="dashboard-title">
        <div class="bar">
            <h2 id="dashboard-title">{{ __('Infravo dashboard') }}</h2>
            <button type="button" class="zoom" aria-label="{{ __('Enlarge screenshot') }}" aria-pressed="false">
                {{ svg('heroicon-o-arrows-pointing-out', 'icon') }}
            </button>
            <form method="dialog">
                <button class="dismiss" aria-label="{{ __('Close') }}" autofocus>{{ svg('heroicon-o-x-mark', 'icon') }}</button>
            </form>
        </div>
        <div class="screen" tabindex="0">
            <img src="{{ $root }}assets/dashboard.png" width="2880" height="1800" loading="lazy"
                 alt="{{ __('English dashboard showing devices, open tickets, annual spending and contract deadlines') }}">
        </div>
    </dialog>

    <div class="support">
        <span>{{ __('Interfaces') }}</span>
        <div class="partner ms">
            <svg viewBox="0 0 21 21" fill="currentColor" aria-hidden="true">
              <path d="M0 0h10v10H0zm11 0h10v10H11zM0 11h10v10H0zm11 0h10v10H11z"/>
            </svg>
            {{ __('Microsoft Intune') }}
        </div>
        <div class="partner">
            <svg viewBox="0 0 32 28" fill="currentColor" aria-hidden="true">
              <path d="M13.5 1h5L32 20l-7 4L16 11 7 24l-7-4z" opacity=".8"/>
              <path d="m0 20 9-5 7 5 7-5 9 5-16 8z"/>
              <path d="M16 11V1h2.5L32 20l-9-5z"/>
            </svg>
            {{ __('Entra ID') }}
        </div>
        <div class="partner" role="img" aria-label="{{ __('SAP') }}">
            <svg aria-hidden="true" viewBox="0 0 80 40" class="sap">
              <path fill="currentColor" d="M0 0H80L40 40H0Z"/>
              <g fill="var(--paper)">
                <path d="M21 11q-5-3-10-2C3 10 2 19 10 21l5 2c3 2-1 5-9 0l-2 5q8 5 15 1c5-3 3-10-3-12l-4-1q-4-2 1-2l6 1z"/>
                <path d="M18 30l8-21h7l8 21h-7l-1-3q-4 1-7 0l-1 3zM27 22q2 1 5 0l-2.5-8z" fill-rule="evenodd"/>
                <path fill-rule="evenodd" d="M39 9h8c12 0 12 15 0 15h-2v6h-6zM45 14v5h2c4 0 4-5 0-5z"/>
              </g>
            </svg>
        </div>
        <div class="partner api">{{ svg('heroicon-o-code-bracket', 'icon') }} {{ __('REST API') }}</div>
    </div>

    @include('website.tour')

    <section class="capabilities" aria-labelledby="overview">
        <p class="kicker">{{ __('Features') }}</p>
        <h2 id="overview">{{ __('From purchase to return.') }}</h2>
        <div class="modules">
            @foreach ([
                ['shopping-cart', __('Procurement'), __('Collect requests, get approvals and turn deliveries into inventory records.')],
                ['computer-desktop', __('Device inventory'), __('Sync devices with Intune, assign them to people and create handover forms as PDFs.')],
                ['lifebuoy', __('Support portal'), __('Employees submit tickets and attachments through their own portal and follow replies there.')],
                ['key', __('Software licenses'), __('Compare purchased licenses with installations to see where you need more seats or have spare ones.')],
                ['banknotes', __('Contracts and budgets'), __('Track notice periods, scheduled payments and actual spending against your annual budget.')],
                ['queue-list', __('Tasks and workflows'), __('Use templates for onboarding and offboarding and assign recurring tasks on a Kanban board.')],
            ] as [$icon, $label, $description])
                <article>
                    {{ svg('heroicon-o-'.$icon, 'icon') }}
                    <h3>{{ $label }}</h3>
                    <p>{{ $description }}</p>
                </article>
            @endforeach
        </div>
        <a class="flat text-link" href="{{ $repository }}/wiki/{{ $locale === 'de' ? 'Funktionsumfang-de' : 'Features' }}">
            {{ __('Explore all features') }} {{ svg('heroicon-o-arrow-up-right', 'icon external') }}
        </a>
    </section>

    <section class="setup" aria-labelledby="install">
        <div class="startcopy">
            <p class="kicker">{{ __('Self-hosting') }}</p>
            <h2 id="install">{{ __('Install Infravo') }}<span class="mark">.</span></h2>
            <p class="req">
                {{ __('Infravo runs on Linux with Docker 24 or later and Compose v2.') }}
                {{ __('Allow at least :ram GB of RAM and :disk GB of free disk space.', ['ram' => Locales::number(4), 'disk' => Locales::number(10)]) }}
            </p>
            <a class="btn primary" href="install.html">
                {{ __('Installation guide') }} {{ svg('heroicon-o-arrow-right', 'icon') }}
            </a>
        </div>
        <img class="blueprint" src="{{ $root }}assets/stack.svg" alt="" width="510" height="360" loading="lazy">
    </section>

    <section class="faq" aria-labelledby="faq-title" id="faq">
        <h2 id="faq-title">{{ __('Common questions') }}</h2>
        <div>
            @foreach ([
                [
                    __('How much does Infravo cost?'),
                    __('Infravo is open source under the AGPL-3.0 license, and you cover your own hosting costs.'),
                    __('There are no per-user license fees.'),
                ],
                [
                    __('Do we need Microsoft 365?'),
                    __('You can sign in with local accounts and import devices from CSV or Excel files.'),
                    __('Microsoft Entra ID and Intune are optional.'),
                ],
                [
                    __('Can we run Infravo offline?'),
                    __('You can prepare installation and update bundles on a connected computer and transfer them to an offline server.'),
                    __('External services such as Intune and vulnerability feeds need a connection to their providers.'),
                ],
                [
                    __('How can we connect other tools?'),
                    __('Use the REST API or the MCP server to work with devices, tickets and contracts.'),
                    __('Access follows the permissions of the account behind each token.'),
                ],
            ] as [$question, $answer, $detail])
                <details>
                    <summary>{{ $question }} {{ svg('heroicon-o-chevron-down', 'icon') }}</summary>
                    <p>{{ $answer }} {{ $detail }}</p>
                </details>
            @endforeach
        </div>
    </section>
@endsection
