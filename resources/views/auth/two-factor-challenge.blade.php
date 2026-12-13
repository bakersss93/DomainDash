<x-guest-layout>
    <x-authentication-card>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <div class="dd-twofactor-surface" id="tf-surface">
            <div class="mb-4 text-sm text-muted" data-tf="code">
                {{ __('Please confirm access to your account by entering the authentication code provided by your authenticator application.') }}
            </div>

            <div class="mb-4 text-sm text-muted" data-tf="recovery" hidden>
                {{ __('Please confirm access to your account by entering one of your emergency recovery codes.') }}
            </div>

            <x-validation-errors class="mb-4" />

            <form method="POST" action="{{ route('two-factor.login') }}">
                @csrf

                <div class="mt-4" data-tf="code">
                    <x-label for="code" value="{{ __('Code') }}" />
                    <x-input id="code" class="block mt-1 w-full" type="text" inputmode="numeric" name="code" autofocus autocomplete="one-time-code" />
                </div>

                <div class="mt-4" data-tf="recovery" hidden>
                    <x-label for="recovery_code" value="{{ __('Recovery Code') }}" />
                    <x-input id="recovery_code" class="block mt-1 w-full" type="text" name="recovery_code" autocomplete="one-time-code" />
                </div>

                <div class="flex items-center justify-end mt-4">
                    <button type="button" class="text-sm text-muted hover:text-ink underline cursor-pointer" data-tf="code" data-tf-go="recovery">
                        {{ __('Use a recovery code') }}
                    </button>

                    <button type="button" class="text-sm text-muted hover:text-ink underline cursor-pointer" data-tf="recovery" data-tf-go="code" hidden>
                        {{ __('Use an authentication code') }}
                    </button>

                    <x-button class="ms-4">
                        {{ __('Log in') }}
                    </x-button>
                </div>
            </form>
        </div>
    </x-authentication-card>

<script @nonce>
    (function () {
        var root = document.getElementById('tf-surface');
        root.addEventListener('click', function (e) {
            var b = e.target.closest('[data-tf-go]');
            if (!b) return;
            var mode = b.getAttribute('data-tf-go');
            root.querySelectorAll('[data-tf]').forEach(function (n) { n.hidden = n.getAttribute('data-tf') !== mode; });
            var input = document.getElementById(mode === 'recovery' ? 'recovery_code' : 'code');
            if (input) input.focus();
        });
    })();
</script>
</x-guest-layout>
