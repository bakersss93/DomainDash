{{-- Shown on SSO set-up pages when the addresses this platform generates are not https. --}}
@unless (\App\Support\Security\UrlHardening::generatedUrlsAreHttps())
    <x-ui.alert variant="warning" title="These sign-in addresses use http, not https">
        Microsoft Entra only accepts https reply addresses (apart from localhost), and sign-in over plain http is not safe.
        Set up HTTPS under <a href="{{ route('admin.https') }}">Settings &rsaquo; HTTPS</a> (the addresses switch to https
        automatically once a certificate is active or "Force HTTPS" is on), or set APP_URL to the https address.
        Then copy the values into Entra again.
    </x-ui.alert>
@endunless
