<!DOCTYPE html>
<html lang="en" class="{{ (auth()->user()->dark_mode ?? false) ? 'dark' : '' }}"
      xmlns:x-on="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name','DomainDash') }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css','resources/js/app.js'])
    @php
        $branding = \App\Models\Setting::get('branding');

        /*
         * Branding overrides: only colours an admin has actually customised are emitted;
         * values equal to the pre-redesign defaults (stored by older settings forms) and
         * anything that is not a hex colour are ignored so the design-system tokens in
         * resources/css/app.css stay authoritative.
         */
        $legacyBrandDefaults = [
            'primary' => '#1f2937', 'accent' => '#06b6d4', 'bg' => '#ffffff', 'text' => '#111827', 'button_text' => '#ffffff',
            'primary_dark' => '#0b1220', 'accent_dark' => '#22d3ee', 'bg_dark' => '#0f172a', 'text_dark' => '#e2e8f0', 'button_text_dark' => '#0f172a',
        ];
        $brandColour = function (string $key) use ($branding, $legacyBrandDefaults) {
            $value = strtolower(trim((string) data_get($branding, $key, '')));
            if (! preg_match('/^#[0-9a-f]{3,8}$/', $value) || $value === ($legacyBrandDefaults[$key] ?? null)) {
                return null;
            }
            return $value;
        };
        $brandCss = function (string $suffix) use ($brandColour) {
            $css = '';
            if ($c = $brandColour('accent'.$suffix)) {
                $css .= "--dd-accent:$c;--dd-accent-strong:color-mix(in srgb,$c 82%,#000);--dd-accent-text:color-mix(in srgb,$c 80%,#000);"
                    ."--dd-accent-soft:color-mix(in srgb,$c 14%,transparent);--dd-sidebar-accent:$c;--dd-focus:$c;";
            }
            if ($c = $brandColour('button_text'.$suffix)) {
                $css .= "--dd-accent-contrast:$c;";
            }
            if ($c = $brandColour('primary'.$suffix)) {
                $css .= "--dd-sidebar:$c;--dd-sidebar-soft:color-mix(in srgb,$c 88%,#fff);";
            }
            if ($c = $brandColour('bg'.$suffix)) {
                $css .= "--dd-canvas:$c;";
            }
            if ($c = $brandColour('text'.$suffix)) {
                $css .= "--dd-text:$c;";
            }
            return $css;
        };
        $brandLight = $brandCss('');
        $brandDark = $brandCss('_dark');
        $brandLogo = data_get($branding, 'logo');
        $logoUrl = $brandLogo ? \Storage::url($brandLogo) : asset('images/domaindash-mark.svg');
    @endphp
    @if ($brandLight !== '' || $brandDark !== '')
        <style>
            @if ($brandLight !== '') :root { {{ $brandLight }} } @endif
            @if ($brandDark !== '') html.dark { {{ $brandDark }} } @endif
        </style>
    @endif
</head>
<body>
    <script @nonce>
        // HTML-escape helper for every page that builds markup from server / API text (XSS defence).
        window.ddEsc = window.ddEsc || function (v) {
            return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        };
        try {
            if (localStorage.getItem('dd.sidebarCollapsed') === '1' && window.matchMedia('(min-width: 1024px)').matches) {
                document.body.classList.add('sidebar-collapsed');
            }
        } catch (e) {}
    </script>
<a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-[100] focus:rounded-md focus:bg-surface focus:px-3 focus:py-2 focus:text-ink focus:shadow-lg">Skip to main content</a>

<div class="app-shell">
    <aside class="sidebar" id="app-sidebar">
        <div class="sidebar-brand">
            <a href="{{ route('dashboard') }}" aria-label="DomainDash home">
                <img class="logo" src="{{ $logoUrl }}" alt="{{ config('app.name', 'DomainDash') }} logo">
                <span class="sidebar-brand__name">DomainDash</span>
            </a>
        </div>
        <nav aria-label="Primary">
            <ul>
                <!-- Dashboard (no submenu) -->
                <li class="nav-item">
                    <a href="{{ route('dashboard') }}" class="nav-link {{ request()->routeIs('dashboard') ? 'active' : '' }}" @if(request()->routeIs('dashboard')) aria-current="page" @endif>
                        <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9.5L12 3l9 6.5V20a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9.5z"/><polyline points="9 21 9 12 15 12 15 21"/></svg></span>
                        <span class="text">Dashboard</span>
                    </a>
                </li>

                @php
                    $__int = \App\Support\Integrations\Integrations::all();
                    $__navUser = auth()->user();
                    $__isStaff = $__navUser && $__navUser->isStaff();
                    // Customers only see what their own clients have; staff see every product. SSL, hosting, purchase and the staff
                    // Internet / Microsoft 365 pages are staff pages and have no customer version, so customers are never offered them.
                    $__showDomains = $__int['synergy'] && ($__isStaff || \App\Support\CustomerServices::owns($__navUser, 'domains'));
                    $__showSsl = $__int['synergy'] && $__isStaff;
                    $__showInternetStaff = $__int['vocus'] && $__isStaff;
                    $__showM365Staff = $__int['microsoft_partner'] && $__isStaff && $__navUser->can('m365.view');
                    $__showBarracudaStaff = $__int['barracuda'] && $__isStaff && $__navUser->can('barracuda.view');
                    $__showServices = $__showSsl || $__showInternetStaff || $__showM365Staff || $__showBarracudaStaff;
                @endphp

                <!-- Domains (with submenu): part of the Synergy Wholesale product -->
                @if($__showDomains)
                <li class="nav-item nav-section {{ request()->routeIs('admin.domains*') ? 'expanded' : '' }}">
                    <button type="button" class="nav-link nav-toggle" data-click="toggleNav" data-args='["$el"]' aria-expanded="false">
                        <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg></span>
                        <span class="text">Domains</span>
                        <span class="arrow"><svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </button>
                    <ul class="nav-submenu">
                        <li class="nav-item">
                            <a href="{{ route('admin.domains') }}" class="nav-link {{ request()->routeIs('admin.domains') && !request()->routeIs('admin.domains.purchase') && !request()->routeIs('admin.domains.transfer') ? 'active' : '' }}" @if(request()->routeIs('admin.domains') && !request()->routeIs('admin.domains.purchase') && !request()->routeIs('admin.domains.transfer')) aria-current="page" @endif>
                                Manage
                            </a>
                        </li>
                        @if($__isStaff)
                        <li class="nav-item">
                            <a href="{{ route('admin.domains.transfer.create') }}" class="nav-link {{ request()->routeIs('admin.domains.transfer*') ? 'active' : '' }}" @if(request()->routeIs('admin.domains.transfer*')) aria-current="page" @endif>
                                New Transfer
                            </a>
                        </li>
                        @endif
                        @if($__isStaff)
                        <li class="nav-item">
                            <a href="{{ route('admin.domains.purchase') }}" class="nav-link {{ request()->routeIs('admin.domains.purchase') ? 'active' : '' }}" @if(request()->routeIs('admin.domains.purchase')) aria-current="page" @endif>
                                Purchase New Domain
                            </a>
                        </li>
                        @endif
                    </ul>
                </li>

                @endif

                <!-- Services (with nested submenus for future expansion); each product only while its integration is on -->
                @if($__showServices)
                <li class="nav-item nav-section {{ request()->routeIs('admin.services.*') || request()->routeIs('admin.m365.*') || request()->routeIs('admin.barracuda.*') ? 'expanded' : '' }}">
                    <button type="button" class="nav-link nav-toggle" data-click="toggleNav" data-args='["$el"]' aria-expanded="false">
                        <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg></span>
                        <span class="text">Services</span>
                        <span class="arrow"><svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </button>
                    <ul class="nav-submenu">
                        @if($__showSsl)
                        <li class="nav-item nav-section {{ request()->routeIs('admin.services.ssl*') || request()->routeIs('admin.services.ssls') ? 'expanded' : '' }}">
                            <button type="button" class="nav-link nav-toggle" data-click="toggleNav" data-args='["$el"]' aria-expanded="false">
                                <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></span>
                                <span class="text">SSLs</span>
                                <span class="arrow"><svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                            </button>
                            <ul class="nav-submenu nested">
                                <li class="nav-item">
                                    <a href="{{ route('admin.services.ssls') }}" class="nav-link {{ request()->routeIs('admin.services.ssls') && !request()->routeIs('admin.services.ssl.purchase') ? 'active' : '' }}" @if(request()->routeIs('admin.services.ssls') && !request()->routeIs('admin.services.ssl.purchase')) aria-current="page" @endif>
                                        Manage SSLs
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a href="{{ route('admin.services.ssl.purchase') }}" class="nav-link {{ request()->routeIs('admin.services.ssl.purchase') ? 'active' : '' }}" @if(request()->routeIs('admin.services.ssl.purchase')) aria-current="page" @endif>
                                        Purchase SSL
                                    </a>
                                </li>
                            </ul>
                        </li>
                        <li class="nav-item nav-section {{ request()->routeIs('admin.services.hosting*') ? 'expanded' : '' }}">
                            <button type="button" class="nav-link nav-toggle" data-click="toggleNav" data-args='["$el"]' aria-expanded="false">
                                <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="3" width="20" height="14" rx="2" ry="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg></span>
                                <span class="text">Hosting Services</span>
                                <span class="arrow"><svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                            </button>
                            <ul class="nav-submenu nested">
                                <li class="nav-item">
                                    <a href="{{ route('admin.services.hosting') }}" class="nav-link {{ request()->routeIs('admin.services.hosting') && !request()->routeIs('admin.services.hosting.purchase') ? 'active' : '' }}" @if(request()->routeIs('admin.services.hosting') && !request()->routeIs('admin.services.hosting.purchase')) aria-current="page" @endif>
                                        Manage Hosting
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a href="{{ route('admin.services.hosting.purchase') }}" class="nav-link {{ request()->routeIs('admin.services.hosting.purchase') ? 'active' : '' }}" @if(request()->routeIs('admin.services.hosting.purchase')) aria-current="page" @endif>
                                        Purchase Hosting
                                    </a>
                                </li>
                            </ul>
                        </li>
                        @endif
                        @if($__showInternetStaff)
                        <li class="nav-item nav-section {{ request()->routeIs('admin.services.internet*') ? 'expanded' : '' }}">
                            <button type="button" class="nav-link nav-toggle" data-click="toggleNav" data-args='["$el"]' aria-expanded="false">
                                <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg></span>
                                <span class="text">Internet</span>
                                <span class="arrow"><svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                            </button>
                            <ul class="nav-submenu nested">
                                <li class="nav-item">
                                    <a href="{{ route('admin.services.internet') }}" class="nav-link {{ request()->routeIs('admin.services.internet') ? 'active' : '' }}" @if(request()->routeIs('admin.services.internet')) aria-current="page" @endif>
                                        Manage Internet
                                    </a>
                                </li>
                                {{-- A new order always starts at Qualify, which hands the LOC ID, address and technology to the order form. --}}
                                @php $__newOrder = request()->routeIs('admin.services.internet.qualify') || request()->routeIs('admin.services.internet.order'); @endphp
                                <li class="nav-item">
                                    <a href="{{ route('admin.services.internet.qualify') }}" class="nav-link {{ $__newOrder ? 'active' : '' }}" @if($__newOrder) aria-current="page" @endif>
                                        New Order
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a href="{{ route('admin.services.internet.transfer') }}" class="nav-link {{ request()->routeIs('admin.services.internet.transfer') ? 'active' : '' }}" @if(request()->routeIs('admin.services.internet.transfer')) aria-current="page" @endif>
                                        Transfer Service
                                    </a>
                                </li>
                            </ul>
                        </li>
                        @endif
                        @if($__showM365Staff)
                        <li class="nav-item nav-section {{ request()->routeIs('admin.m365.*') ? 'expanded' : '' }}">
                            <button type="button" class="nav-link nav-toggle" data-click="toggleNav" data-args='["$el"]' aria-expanded="false">
                                <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M18 10h-1.26A8 8 0 1 0 9 20h9a5 5 0 0 0 0-10z"/></svg></span>
                                <span class="text">Microsoft 365</span>
                                <span class="arrow"><svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                            </button>
                            <ul class="nav-submenu nested">
                                <li class="nav-item">
                                    <a href="{{ route('admin.m365.index') }}" class="nav-link {{ request()->routeIs('admin.m365.*') ? 'active' : '' }}" @if(request()->routeIs('admin.m365.*')) aria-current="page" @endif>
                                        Manage Microsoft 365
                                    </a>
                                </li>
                            </ul>
                        </li>
                        @endif
                        @if($__showBarracudaStaff)
                        <li class="nav-item nav-section {{ request()->routeIs('admin.barracuda.*') ? 'expanded' : '' }}">
                            <button type="button" class="nav-link nav-toggle" data-click="toggleNav" data-args='["$el"]' aria-expanded="false">
                                <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></span>
                                <span class="text">Barracuda</span>
                                <span class="arrow"><svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                            </button>
                            <ul class="nav-submenu nested">
                                <li class="nav-item">
                                    <a href="{{ route('admin.barracuda.index') }}" class="nav-link {{ request()->routeIs('admin.barracuda.*') ? 'active' : '' }}" @if(request()->routeIs('admin.barracuda.*')) aria-current="page" @endif>
                                        Manage Barracuda
                                    </a>
                                </li>
                            </ul>
                        </li>
                        @endif
                    </ul>
                </li>
                @endif

                {{-- Customers only: shown when at least one of their clients has an internet service --}}
                @php
                    $__showCustomerInternet = $__int['vocus'] && $__navUser && ! $__isStaff && $__navUser->can('internet.view')
                        && \App\Support\CustomerServices::owns($__navUser, 'internet');
                @endphp
                @if($__showCustomerInternet)
                    <li class="nav-item">
                        <a href="{{ route('internet.index') }}" class="nav-link {{ request()->routeIs('internet.*') ? 'active' : '' }}" @if(request()->routeIs('internet.*')) aria-current="page" @endif>
                            <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg></span>
                            <span class="text">Internet</span>
                        </a>
                    </li>
                @endif

                @php
                    $__showCustomerM365 = $__int['microsoft_partner'] && $__navUser && ! $__navUser->isStaff() && $__navUser->can('m365.view')
                        && \App\Support\CustomerServices::owns($__navUser, 'm365');
                @endphp
                @if($__showCustomerM365)
                    <li class="nav-item">
                        <a href="{{ route('m365.index') }}" class="nav-link {{ request()->routeIs('m365.*') ? 'active' : '' }}" @if(request()->routeIs('m365.*')) aria-current="page" @endif>
                            <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M18 10h-1.26A8 8 0 1 0 9 20h9a5 5 0 0 0 0-10z"/></svg></span>
                            <span class="text">Microsoft 365</span>
                        </a>
                    </li>
                @endif

                @php
                    $__showCustomerBarracuda = $__int['barracuda'] && $__navUser && ! $__navUser->isStaff() && $__navUser->can('barracuda.view')
                        && \App\Support\CustomerServices::owns($__navUser, 'barracuda');
                @endphp
                @if($__showCustomerBarracuda)
                    <li class="nav-item">
                        <a href="{{ route('barracuda.index') }}" class="nav-link {{ request()->routeIs('barracuda.*') ? 'active' : '' }}" @if(request()->routeIs('barracuda.*')) aria-current="page" @endif>
                            <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></span>
                            <span class="text">Email security</span>
                        </a>
                    </li>
                @endif

                <li class="nav-item nav-section {{ request()->routeIs('tickets.*') || request()->routeIs('help.*') ? 'expanded' : '' }}">
                    <button type="button" class="nav-link nav-toggle" data-click="toggleNav" data-args='["$el"]' aria-expanded="false">
                        <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
                        <span class="text">Support</span>
                        <span class="arrow"><svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                    </button>
                    <ul class="nav-submenu">
                        @if($__int['halo'])
                        @can('tickets.create')
                        <li class="nav-item">
                            <a href="{{ route('tickets.create') }}" class="nav-link {{ request()->routeIs('tickets.create') ? 'active' : '' }}" @if(request()->routeIs('tickets.create')) aria-current="page" @endif>
                                Log Support Ticket
                            </a>
                        </li>
                        @endcan
                        <li class="nav-item">
                            <a href="{{ route('tickets.index') }}" class="nav-link {{ request()->routeIs('tickets.index') ? 'active' : '' }}" @if(request()->routeIs('tickets.index')) aria-current="page" @endif>
                                View Support Requests
                            </a>
                        </li>
                        @endif
                        <li class="nav-item">
                            <a href="{{ route('help.index') }}" class="nav-link {{ request()->routeIs('help.*') ? 'active' : '' }}" @if(request()->routeIs('help.*')) aria-current="page" @endif>
                                Help
                            </a>
                        </li>
                    </ul>
                </li>

                <!-- Admin Section (hidden for non-admin users) -->
                @role('Administrator')
                    <li class="nav-item nav-section {{ request()->routeIs('admin.clients*') || request()->routeIs('admin.users*') || request()->routeIs('admin.settings*') || request()->routeIs('admin.sso.*') || request()->routeIs('admin.https*') || request()->routeIs('admin.notifications.templates*') || request()->routeIs('admin.apikeys') || request()->routeIs('admin.dashboard') || request()->routeIs('admin.domains.pricing*') || request()->routeIs('admin.audit.*') ? 'expanded' : '' }}">
                        <button type="button" class="nav-link nav-toggle" data-click="toggleNav" data-args='["$el"]' aria-expanded="false">
                            <span class="icon"><svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg></span>
                            <span class="text">Admin</span>
                            <span class="arrow"><svg aria-hidden="true" focusable="false" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>
                        </button>
                        <ul class="nav-submenu">
                            <li class="nav-item">
                                <a href="{{ route('admin.clients.index') }}" class="nav-link {{ request()->routeIs('admin.clients*') ? 'active' : '' }}" @if(request()->routeIs('admin.clients*')) aria-current="page" @endif>
                                    Clients
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="{{ route('admin.users') }}" class="nav-link {{ request()->routeIs('admin.users*') ? 'active' : '' }}" @if(request()->routeIs('admin.users*')) aria-current="page" @endif>
                                    Users
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="{{ route('admin.permissions') }}" class="nav-link {{ request()->routeIs('admin.permissions*') ? 'active' : '' }}" @if(request()->routeIs('admin.permissions*')) aria-current="page" @endif>
                                    Roles & Permissions
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="{{ route('admin.apikeys') }}" class="nav-link {{ request()->routeIs('admin.apikeys') ? 'active' : '' }}" @if(request()->routeIs('admin.apikeys')) aria-current="page" @endif>
                                    API Keys
                                </a>
                            </li>
                            <li class="nav-item">
                                {{-- Single sign-on is a Settings tile, so the SSO pages keep Settings highlighted. --}}
                                <a href="{{ route('admin.settings') }}" class="nav-link {{ request()->routeIs('admin.settings*') || request()->routeIs('admin.sso.*') ? 'active' : '' }}" @if(request()->routeIs('admin.settings*') || request()->routeIs('admin.sso.*')) aria-current="page" @endif>
                                    Settings
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="{{ route('admin.notifications.templates') }}" class="nav-link {{ request()->routeIs('admin.notifications.templates*') ? 'active' : '' }}" @if(request()->routeIs('admin.notifications.templates*')) aria-current="page" @endif>
                                    Email Templates
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="{{ route('admin.dashboard') }}" class="nav-link {{ request()->routeIs('admin.dashboard') ? 'active' : '' }}" @if(request()->routeIs('admin.dashboard')) aria-current="page" @endif>
                                    System Status
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="{{ route('admin.audit.index') }}" class="nav-link {{ request()->routeIs('admin.audit.*') ? 'active' : '' }}" @if(request()->routeIs('admin.audit.*')) aria-current="page" @endif>
                                    Audit Logs
                                </a>
                            </li>
                            @if($__int['synergy'])
                            @can('domain-pricing.view')
                            <li class="nav-item"> 
                                <a href="{{ route('admin.domains.pricing') }}" class="nav-link {{ request()->routeIs('admin.domains.pricing*') ? 'active' : '' }}" @if(request()->routeIs('admin.domains.pricing*')) aria-current="page" @endif> 
                                    Domain Pricing
                                </a>
                            </li>
                            @endcan
                            @endif
                        </ul>
                    </li>
                @endrole
            </ul>
        </nav>
    </aside>
    <div class="sidebar-scrim" aria-hidden="true"></div>

    <main class="app-main">
        <div class="topbar">
            <div class="topbar-left">
                <button type="button" class="topbar-icon-btn topbar-menu-btn" data-sidebar-toggle aria-controls="app-sidebar" aria-expanded="false" aria-label="Toggle navigation menu">
                    <x-ui.icon name="menu" />
                </button>
            </div>

            <div class="topbar-right">
                <form method="POST" action="{{ route('me.toggle-dark') }}">
                    @csrf
                    <button type="submit" class="topbar-icon-btn" aria-label="Switch to {{ (auth()->user()->dark_mode ?? false) ? 'light' : 'dark' }} mode" title="Switch to {{ (auth()->user()->dark_mode ?? false) ? 'light' : 'dark' }} mode">
                        <x-ui.icon :name="(auth()->user()->dark_mode ?? false) ? 'sun' : 'moon'" />
                    </button>
                </form>

                @include('layouts.partials.notification-centre')

                <div class="user-menu">
                    <details>
                        <summary aria-label="Account menu">
                            <span class="user-avatar-circle" aria-hidden="true">
                                {{ strtoupper(mb_substr(auth()->user()->name ?? 'U', 0, 1)) }}
                            </span>
                            <span class="user-name-text">
                                {{ auth()->user()->name ?? 'User' }}
                            </span>
                        </summary>
                        <div class="user-menu-menu">
                            @integration('halo')<a href="{{ route('tickets.index') }}">Support requests</a>@endintegration

                            <button type="button" class="user-menu-button" id="open-account-settings">
                                Account Settings
                            </button>

                            <form method="POST" action="{{ route('me.toggle-dark') }}">
                                @csrf
                                <button type="submit" class="user-menu-button">
                                    Toggle dark mode
                                </button>
                            </form>

                            <form method="POST" action="/logout">
                                @csrf
                                <button type="submit" class="user-menu-button">
                                    Logout
                                </button>
                            </form>
                        </div>
                    </details>
                </div>
            </div>
        </div>

        <div class="app-content" id="main-content" tabindex="-1">
            @php
                $isImpersonating = session()->has('impersonate_as');
                $statusMessage = session('status');
                $statusIsError = is_string($statusMessage)
                    && preg_match('/\b(unable|failed|failure|error|could not|cannot|can\'t|invalid|denied)\b/i', $statusMessage);
            @endphp
            @if (session('status') || $isImpersonating)
                <div class="dd-flash-banner {{ $isImpersonating ? 'is-impersonating' : ($statusIsError ? 'is-error' : 'is-status') }}"
                     role="{{ ($isImpersonating || $statusIsError) ? 'alert' : 'status' }}">
                    <span>
                        {{ session('status') ?? ('You are currently impersonating '.(auth()->user()->email ?? 'this user').'.') }}
                    </span>
                    @if ($isImpersonating)
                        <form method="POST" action="{{ route('admin.users.stop-impersonate') }}">
                            @csrf
                            <button type="submit" class="dd-flash-action">Stop impersonating</button>
                        </form>
                    @endif
                </div>
            @endif
            @if (session('success'))
                <x-ui.alert variant="success">{{ session('success') }}</x-ui.alert>
            @endif
            @if (session('error'))
                <x-ui.alert variant="danger">{{ session('error') }}</x-ui.alert>
            @endif

            @if (isset($slot) && $slot instanceof \Illuminate\View\ComponentSlot)
                {{ $slot }}
            @endif
            @yield('content')
        </div>
    </main>
</div>

<script @nonce>
    document.addEventListener('DOMContentLoaded', function () {
        // Nav sections that start expanded expose that state to assistive tech.
        document.querySelectorAll('.nav-section.expanded > .nav-toggle').forEach(function (el) {
            el.setAttribute('aria-expanded', 'true');
        });
    });
</script>

<div id="accountSettingsModal" class="account-modal-backdrop">
    <div class="account-modal" role="dialog" aria-modal="true" aria-labelledby="accountSettingsTitle">
        <div class="account-modal-header">
            <h2 id="accountSettingsTitle" style="margin:0;font-size:1.2rem;">Account Settings</h2>
            <button type="button" class="mfa-link-btn" id="closeAccountSettings">Close</button>
        </div>

        <div class="account-modal-grid">
            <div>
                <label for="accountName">Name</label>
                <input type="text" id="accountName">
            </div>
            <div>
                <label for="accountEmail">Email</label>
                <input type="email" id="accountEmail">
            </div>
        </div>

        <div id="accountStatus" class="account-status" aria-live="polite"></div>

        <p id="accountMicrosoft" style="display:none;font-size:0.85rem;margin:0.5rem 0;"></p>

        <div class="account-action-list">
            <button type="button" class="btn-accent" id="openPasswordModal">Change Password</button>
            <button type="button" class="btn-accent" id="accountReenrollMfa">Re-enroll MFA</button>
            <button type="button" class="btn-accent" id="accountRecoveryCodes" style="display:none;">Regenerate recovery codes</button>
        </div>

        <div class="account-modal-grid" id="recoveryCodesCodeWrap" style="display:none;">
            <div>
                <label for="recoveryCodesMfaCode">Authenticator code required to generate new recovery codes</label>
                <input type="text" id="recoveryCodesMfaCode" inputmode="numeric" autocomplete="one-time-code" placeholder="Enter the 6-digit code from your authenticator app">
                <p class="mfa-step-note">Generating new codes immediately invalidates all of your old recovery codes.</p>
            </div>
        </div>

        <div class="account-modal-grid" id="reenrollMfaCodeWrap" style="display:none;">
            <div>
                <label for="reenrollMfaCode">MFA code required for re-enroll</label>
                <input type="text" id="reenrollMfaCode" inputmode="numeric" autocomplete="one-time-code" placeholder="Enter current MFA code">
            </div>
        </div>

        <div class="account-modal-actions">
            <button type="button" class="btn-secondary" id="cancelAccountSave">Cancel</button>
            <button type="button" class="btn-accent" id="saveAccountSettings">Save Profile</button>
        </div>
    </div>
</div>

<div id="changePasswordModal" class="account-modal-backdrop">
    <div class="account-modal" role="dialog" aria-modal="true" aria-labelledby="changePasswordTitle">
        <div class="account-modal-header">
            <h2 id="changePasswordTitle" style="margin:0;font-size:1.2rem;">Change Password</h2>
            <button type="button" class="mfa-link-btn" id="closePasswordModal">Close</button>
        </div>

        <div class="account-modal-grid">
            <div>
                <label for="accountCurrentPassword">Current password</label>
                <input type="password" id="accountCurrentPassword">
            </div>
            <div>
                <label for="accountNewPassword">New password</label>
                <input type="password" id="accountNewPassword">
            </div>
            <div>
                <label for="accountNewPasswordConfirm">Confirm new password</label>
                <input type="password" id="accountNewPasswordConfirm">
            </div>
            <div id="passwordMfaCodeWrap" style="display:none;">
                <label for="passwordMfaCode">MFA code required for password change</label>
                <input type="text" id="passwordMfaCode" inputmode="numeric" autocomplete="one-time-code" placeholder="Enter MFA code">
            </div>
        </div>

        <div id="passwordStatus" class="account-status" aria-live="polite"></div>

        <div class="account-modal-actions">
            <button type="button" class="btn-secondary" id="cancelPasswordChange">Cancel</button>
            <button type="button" class="btn-accent" id="submitPasswordChange">Update Password</button>
        </div>
    </div>
</div>

@php
    $mfaSetupSession = session('mfa.setup', []);
    $showMfaModal = (bool) ($mfaSetupSession['show'] ?? false);
    $forceMfaModal = (bool) ($mfaSetupSession['required'] ?? false);
@endphp

<div id="mfaSetupModal" class="mfa-modal-backdrop {{ $showMfaModal ? 'is-visible' : '' }}" data-required="{{ $forceMfaModal ? '1' : '0' }}">
    <div class="mfa-modal" role="dialog" aria-modal="true" aria-labelledby="mfaSetupTitle">
        <h2 id="mfaSetupTitle">Secure your account with MFA</h2>

        <section class="mfa-step is-visible" id="mfaStepIntro">
            <p>Would you like to configure MFA now to better secure your login?</p>
            <div class="mfa-modal-actions">
                @if (! $forceMfaModal)
                    <button type="button" class="btn-secondary" id="dismissMfaSetup">Remind me later</button>
                @endif
                <button type="button" class="btn-accent" id="mfaIntroNext">Next</button>
            </div>
        </section>

        <section class="mfa-step" id="mfaStepQr">
            <p>Step 2 of 3: Use Google Authenticator (or any TOTP app) and scan the QR code below.</p>
            <div class="mfa-modal-qr" id="mfaQrContainer">
                <span id="mfaLoadingText">Generating QR code...</span>
            </div>
            <div class="mfa-modal-grid">
                <div>
                    <label for="mfaSetupKey" style="display:block;font-size:0.84rem;margin-bottom:4px;">Setup Key</label>
                    <input id="mfaSetupKey" type="text" readonly>
                </div>
            </div>
            <p class="mfa-step-note">If scanning fails, manually enter the setup key in your authenticator app.</p>
            <div class="mfa-modal-actions">
                @if (! $forceMfaModal)
                    <button type="button" class="mfa-link-btn" id="cancelMfaSetup">Cancel</button>
                @endif
                <button type="button" class="btn-accent" id="mfaQrNext">Next</button>
            </div>
        </section>

        <section class="mfa-step" id="mfaStepVerify">
            <p>Step 3 of 3: Enter the 6-digit code generated by your authenticator app to finish setup.</p>
            <div class="mfa-modal-grid">
                <div>
                    <label for="mfaCodeInput" style="display:block;font-size:0.84rem;margin-bottom:4px;">Authenticator code</label>
                    <input id="mfaCodeInput" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="10" placeholder="Enter 6-digit code">
                </div>
            </div>
            <div id="mfaStatus" class="mfa-status" aria-live="polite"></div>
            <div class="mfa-modal-actions">
                <button type="button" class="btn-secondary" id="mfaVerifyBack">Back</button>
                <button type="button" class="btn-accent" id="confirmMfaSetup">Verify and save MFA</button>
            </div>
        </section>
    </div>
</div>

<div id="recoveryCodesModal" class="mfa-modal-backdrop" style="z-index:90;">
    <div class="mfa-modal" role="dialog" aria-modal="true" aria-labelledby="recoveryCodesTitle">
        <h2 id="recoveryCodesTitle">Save your recovery codes</h2>
        <p><strong>Store these codes somewhere safe, such as a password manager.</strong> Each code can be used once to sign in if you lose access to your authenticator app. They are shown only now and cannot be viewed again; you can generate a new set from Account Settings.</p>
        <pre id="recoveryCodesList" class="mfa-recovery-list" tabindex="0" aria-label="Recovery codes"></pre>
        <div class="mfa-modal-actions" style="justify-content:flex-start;">
            <button type="button" class="btn-secondary" id="recoveryCodesCopy">Copy</button>
            <button type="button" class="btn-secondary" id="recoveryCodesDownload">Download</button>
        </div>
        <label style="display:flex;gap:0.5rem;align-items:center;margin-top:0.875rem;font-size:0.9rem;">
            <input type="checkbox" id="recoveryCodesSaved"> I have saved these recovery codes
        </label>
        <div id="recoveryCodesStatus" class="mfa-status" aria-live="polite"></div>
        <div class="mfa-modal-actions">
            <button type="button" class="btn-accent" id="recoveryCodesDone" disabled>Done</button>
        </div>
    </div>
</div>

<script @nonce>
    window.ddRecoveryCodes = (function () {
        const modal = document.getElementById('recoveryCodesModal');
        const list = document.getElementById('recoveryCodesList');
        const saved = document.getElementById('recoveryCodesSaved');
        const done = document.getElementById('recoveryCodesDone');
        const copyBtn = document.getElementById('recoveryCodesCopy');
        const downloadBtn = document.getElementById('recoveryCodesDownload');
        const note = document.getElementById('recoveryCodesStatus');
        let codes = [];
        let onDone = function () {};

        function text() { return codes.join('\n') + '\n'; }

        copyBtn.addEventListener('click', async function () {
            try {
                await navigator.clipboard.writeText(text());
                note.textContent = 'Copied to clipboard.';
                note.className = 'mfa-status is-ok';
            } catch (e) {
                const range = document.createRange();
                range.selectNodeContents(list);
                const sel = window.getSelection();
                sel.removeAllRanges();
                sel.addRange(range);
                note.textContent = 'Press Ctrl+C (or Cmd+C) to copy the selected codes.';
                note.className = 'mfa-status';
            }
        });

        downloadBtn.addEventListener('click', function () {
            const blob = new Blob(['Recovery codes for ' + window.location.host + '\nEach code can be used once.\n\n' + text()], { type: 'text/plain' });
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = 'recovery-codes.txt';
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
        });

        saved.addEventListener('change', function () { done.disabled = !saved.checked; });

        done.addEventListener('click', function () {
            modal.classList.remove('is-visible');
            list.textContent = '';
            codes = [];
            onDone();
        });

        return {
            show: function (newCodes, callback) {
                codes = newCodes.slice();
                onDone = callback || function () {};
                list.textContent = codes.join('\n');
                saved.checked = false;
                done.disabled = true;
                note.textContent = '';
                modal.classList.add('is-visible');
            }
        };
    })();
</script>

<script @nonce>
    (function () {
        const openBtn = document.getElementById('open-account-settings');
        const closeBtn = document.getElementById('closeAccountSettings');
        const cancelBtn = document.getElementById('cancelAccountSave');
        const saveBtn = document.getElementById('saveAccountSettings');
        const modal = document.getElementById('accountSettingsModal');
        const nameInput = document.getElementById('accountName');
        const emailInput = document.getElementById('accountEmail');
        const status = document.getElementById('accountStatus');
        const openPasswordBtn = document.getElementById('openPasswordModal');
        const reenrollBtn = document.getElementById('accountReenrollMfa');
        const passwordModal = document.getElementById('changePasswordModal');
        const closePasswordBtn = document.getElementById('closePasswordModal');
        const cancelPasswordBtn = document.getElementById('cancelPasswordChange');
        const submitPasswordBtn = document.getElementById('submitPasswordChange');
        const currentPasswordInput = document.getElementById('accountCurrentPassword');
        const newPasswordInput = document.getElementById('accountNewPassword');
        const newPasswordConfirmInput = document.getElementById('accountNewPasswordConfirm');
        const passwordStatus = document.getElementById('passwordStatus');
        const passwordMfaCodeWrap = document.getElementById('passwordMfaCodeWrap');
        const passwordMfaCodeInput = document.getElementById('passwordMfaCode');
        const reenrollMfaCodeWrap = document.getElementById('reenrollMfaCodeWrap');
        const reenrollMfaCodeInput = document.getElementById('reenrollMfaCode');
        const recoveryBtn = document.getElementById('accountRecoveryCodes');
        const recoveryWrap = document.getElementById('recoveryCodesCodeWrap');
        const recoveryInput = document.getElementById('recoveryCodesMfaCode');
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        if (!openBtn || !modal) {
            return;
        }

        let mfaConfigured = false;

        function setStatus(el, message, tone = '') {
            if (!el) {
                return;
            }
            el.textContent = message;
            el.className = 'account-status' + (tone ? ' ' + tone : '');
        }

        async function request(url, payload = null) {
            const options = {
                method: payload ? 'POST' : 'GET',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'Content-Type': 'application/json'
                }
            };

            if (payload) {
                options.body = JSON.stringify(payload);
            }

            const response = await fetch(url, options);
            const data = await response.json();

            if (!response.ok) {
                throw new Error(data.message || 'Request failed');
            }

            return data;
        }

        function closeModal(target) {
            if (target) {
                target.classList.remove('is-open');
            }
        }

        function openModal(target) {
            if (target) {
                target.classList.add('is-open');
            }
        }

        async function loadAccount() {
            setStatus(status, 'Loading account details...');
            const data = await request('{{ route('me.account.details') }}');
            nameInput.value = data.name || '';
            emailInput.value = data.email || '';
            emailInput.dataset.original = emailInput.value;
            mfaConfigured = !!data.mfa_configured;
            const msEl = document.getElementById('accountMicrosoft');
            if (msEl) {
                if (data.microsoft && data.microsoft.linked) {
                    msEl.textContent = 'Linked Microsoft account: ' + (data.microsoft.upn || data.email) + ' (tenant ' + data.microsoft.tenant_id + '). Ask your administrator to unlink it if it is wrong.';
                    msEl.style.display = 'block';
                } else {
                    msEl.style.display = 'none';
                }
            }
            if (passwordMfaCodeWrap) {
                passwordMfaCodeWrap.style.display = 'none';
            }
            if (reenrollMfaCodeWrap) {
                reenrollMfaCodeWrap.style.display = 'none';
            }
            if (passwordMfaCodeInput) {
                passwordMfaCodeInput.value = '';
            }
            if (reenrollMfaCodeInput) {
                reenrollMfaCodeInput.value = '';
            }
            if (recoveryBtn) {
                recoveryBtn.style.display = mfaConfigured ? '' : 'none';
            }
            if (recoveryWrap) {
                recoveryWrap.style.display = 'none';
            }
            if (recoveryInput) {
                recoveryInput.value = '';
            }
            setStatus(status, '', '');
        }

        openBtn.addEventListener('click', async function () {
            try {
                await loadAccount();
                openModal(modal);
            } catch (error) {
                setStatus(status, error.message, 'is-error');
                openModal(modal);
            }
        });

        [closeBtn, cancelBtn].forEach((btn) => {
            if (btn) {
                btn.addEventListener('click', function () {
                    closeModal(modal);
                });
            }
        });

        saveBtn.addEventListener('click', async function () {
            try {
                const payload = { name: nameInput.value, email: emailInput.value };
                if (emailInput.dataset.original && emailInput.dataset.original.toLowerCase() !== emailInput.value.toLowerCase()) {
                    const pw = window.prompt('Enter your current password to change your email address:');
                    if (!pw) { setStatus(status, 'Email not changed: password required.', 'is-error'); return; }
                    payload.current_password = pw;
                }
                await request('{{ route('me.account.update') }}', payload);
                emailInput.dataset.original = emailInput.value;
                setStatus(status, 'Account updated successfully.', 'is-ok');
            } catch (error) {
                setStatus(status, error.message, 'is-error');
            }
        });

        if (openPasswordBtn) {
            openPasswordBtn.addEventListener('click', function () {
                setStatus(passwordStatus, '', '');
                if (passwordMfaCodeWrap) {
                    passwordMfaCodeWrap.style.display = mfaConfigured ? 'block' : 'none';
                }
                if (passwordMfaCodeInput) {
                    passwordMfaCodeInput.value = '';
                }
                openModal(passwordModal);
            });
        }

        [closePasswordBtn, cancelPasswordBtn].forEach((btn) => {
            if (btn) {
                btn.addEventListener('click', function () {
                    closeModal(passwordModal);
                });
            }
        });

        if (submitPasswordBtn) {
            submitPasswordBtn.addEventListener('click', async function () {
                try {
                    await request('{{ route('me.account.password') }}', {
                        current_password: currentPasswordInput.value,
                        password: newPasswordInput.value,
                        password_confirmation: newPasswordConfirmInput.value,
                        mfa_code: mfaConfigured ? (passwordMfaCodeInput?.value || '') : ''
                    });
                    setStatus(passwordStatus, 'Password updated successfully.', 'is-ok');
                    currentPasswordInput.value = '';
                    newPasswordInput.value = '';
                    newPasswordConfirmInput.value = '';
                } catch (error) {
                    setStatus(passwordStatus, error.message, 'is-error');
                }
            });
        }

        if (reenrollBtn) {
            reenrollBtn.addEventListener('click', async function () {
                if (mfaConfigured && reenrollMfaCodeWrap && reenrollMfaCodeInput && !reenrollMfaCodeInput.value.trim()) {
                    reenrollMfaCodeWrap.style.display = 'block';
                    setStatus(status, 'Enter your current MFA code, then click Re-enroll MFA again.', 'is-error');
                    reenrollMfaCodeInput.focus();
                    return;
                }

                try {
                    await request('{{ route('me.account.mfa-reenroll') }}', {
                        mfa_code: mfaConfigured ? (reenrollMfaCodeInput?.value || '') : ''
                    });
                    window.location.reload();
                } catch (error) {
                    setStatus(status, error.message, 'is-error');
                }
            });
        }

        if (recoveryBtn) {
            recoveryBtn.addEventListener('click', async function () {
                if (recoveryWrap && recoveryInput && !recoveryInput.value.trim()) {
                    recoveryWrap.style.display = 'block';
                    setStatus(status, 'Enter your current authenticator code, then click Regenerate recovery codes again.', 'is-error');
                    recoveryInput.focus();
                    return;
                }

                try {
                    const data = await request('{{ route('me.account.mfa-recovery-codes') }}', {
                        mfa_code: recoveryInput?.value || ''
                    });
                    recoveryInput.value = '';
                    recoveryWrap.style.display = 'none';
                    setStatus(status, '', '');
                    window.ddRecoveryCodes.show(data.recovery_codes || [], function () {});
                } catch (error) {
                    setStatus(status, error.message, 'is-error');
                }
            });
        }

        [modal, passwordModal].forEach((dlg) => {
            if (!dlg) {
                return;
            }
            dlg.addEventListener('click', function (event) {
                if (event.target === dlg) {
                    closeModal(dlg);
                }
            });
        });
    })();
</script>

<script @nonce>
    (function () {
        const modal = document.getElementById('mfaSetupModal');
        if (!modal || !modal.classList.contains('is-visible')) {
            return;
        }

        const stepIntro = document.getElementById('mfaStepIntro');
        const stepQr = document.getElementById('mfaStepQr');
        const stepVerify = document.getElementById('mfaStepVerify');
        const qrContainer = document.getElementById('mfaQrContainer');
        const setupKeyInput = document.getElementById('mfaSetupKey');
        const codeInput = document.getElementById('mfaCodeInput');
        const status = document.getElementById('mfaStatus');
        const dismissBtn = document.getElementById('dismissMfaSetup');
        const cancelBtn = document.getElementById('cancelMfaSetup');
        const introNextBtn = document.getElementById('mfaIntroNext');
        const qrNextBtn = document.getElementById('mfaQrNext');
        const verifyBackBtn = document.getElementById('mfaVerifyBack');
        const confirmBtn = document.getElementById('confirmMfaSetup');
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        function switchStep(step) {
            [stepIntro, stepQr, stepVerify].forEach((el) => {
                el.classList.remove('is-visible');
            });
            step.classList.add('is-visible');
        }

        function setStatus(message, tone = '') {
            status.textContent = message;
            status.className = 'mfa-status' + (tone ? ' ' + tone : '');
        }

        async function request(url, payload = null) {
            const options = {
                method: payload ? 'POST' : 'GET',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'Content-Type': 'application/json'
                }
            };

            if (payload) {
                options.body = JSON.stringify(payload);
            }

            const response = await fetch(url, options);
            const data = await response.json();

            if (!response.ok) {
                throw new Error(data.message || 'Request failed');
            }

            return data;
        }

        function renderSetup(data) {
            if (data.configured) {
                setStatus('MFA is already configured.', 'is-ok');
                setTimeout(() => window.location.reload(), 500);
                return;
            }

            setupKeyInput.value = data.setup_key || '';
            qrContainer.innerHTML = data.qr_svg || '<span>Unable to render QR code.</span>';
            setStatus('', '');
        }

        async function prepareQrStep() {
            qrContainer.innerHTML = '<span id="mfaLoadingText">Generating QR code...</span>';
            try {
                const statusData = await request('{{ route('me.mfa.status') }}');
                if (statusData.ready) {
                    renderSetup(statusData);
                    return true;
                }
                const startData = await request('{{ route('me.mfa.start') }}', {});
                renderSetup(startData);
                return true;
            } catch (error) {
                qrContainer.innerHTML = '<span>Could not generate MFA setup.</span>';
                setStatus(error.message, 'is-error');
                return false;
            }
        }

        async function dismissPrompt() {
            try {
                await request('{{ route('me.mfa.dismiss') }}', {});
                modal.classList.remove('is-visible');
            } catch (error) {
                setStatus(error.message, 'is-error');
                switchStep(stepVerify);
            }
        }

        if (dismissBtn) {
            dismissBtn.addEventListener('click', dismissPrompt);
        }

        if (cancelBtn) {
            cancelBtn.addEventListener('click', dismissPrompt);
        }

        introNextBtn.addEventListener('click', async function () {
            switchStep(stepQr);
            await prepareQrStep();
        });

        qrNextBtn.addEventListener('click', function () {
            switchStep(stepVerify);
            codeInput.focus();
        });

        verifyBackBtn.addEventListener('click', function () {
            switchStep(stepQr);
        });

        confirmBtn.addEventListener('click', async function () {
            const code = codeInput.value.trim();
            if (!code) {
                setStatus('Enter a valid authenticator code.', 'is-error');
                return;
            }

            confirmBtn.disabled = true;
            try {
                const result = await request('{{ route('me.mfa.confirm') }}', { code });
                if (result.recovery_codes && result.recovery_codes.length) {
                    setStatus('MFA configured successfully.', 'is-ok');
                    window.ddRecoveryCodes.show(result.recovery_codes, function () { window.location.reload(); });
                } else {
                    setStatus('MFA configured successfully. Reloading...', 'is-ok');
                    setTimeout(() => window.location.reload(), 600);
                }
            } catch (error) {
                setStatus(error.message, 'is-error');
            } finally {
                confirmBtn.disabled = false;
            }
        });
    })();
</script>

@auth
    @include('layouts.partials.session-timeout')
@endauth

</body>
</html>
