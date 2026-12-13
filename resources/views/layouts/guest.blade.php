<!DOCTYPE html>
@php $loginBg = \App\Support\Branding::loginBackground(); @endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @if ($loginBg) style="{{ $loginBg['css'] }}" @endif>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'DomainDash') }}</title>
        <link rel="icon" href="{{ asset('favicon.ico') }}">

        {{-- Signed-out visitors have no dark_mode preference: follow the OS setting, unless the owner set a login
             background (Settings > Branding): then the login pages always use the light card on that colour. --}}
        @unless ($loginBg)
        <script @nonce>
            try {
                if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        </script>
        @endunless

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])

        <!-- Styles -->
        @livewireStyles
    </head>
    <body @if ($loginBg) class="dd-login-branded dd-login-on-{{ $loginBg['tone'] }}" @endif>
        <div class="font-sans text-ink antialiased">
            {{ $slot }}
        </div>

        @livewireScripts
    </body>
</html>
