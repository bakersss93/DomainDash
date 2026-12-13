{{--
  "Enable <integration>" switch at the top of an integration's settings page (Administrator area).
  Expects: $integration (registry key), $integrationOn. Posts to admin.integrations.update (audited).
  Synergy Wholesale needs an extra confirmation tick before it can be switched off.
--}}
@php
    use App\Support\Integrations\Integrations;
    $intName = Integrations::name($integration);
    $needsSetup = $integrationOn && ! Integrations::ready($integration);
    $needsConfirm = $integrationOn && $integration === Integrations::SYNERGY;
@endphp
<section class="dd-int-switch {{ $integrationOn ? ($needsSetup ? 'dd-int-switch--warn' : 'dd-int-switch--on') : '' }}" data-integration-switch="{{ $integration }}" aria-label="Enable {{ $intName }}">
    <div class="dd-int-switch__text">
        <h2 class="dd-int-switch__title" id="int-switch-{{ $integration }}">
            Enable {{ $intName }}
            @if ($integrationOn)
                <x-ui.badge variant="success">Enabled</x-ui.badge>
            @else
                <x-ui.badge variant="neutral">Disabled</x-ui.badge>
            @endif
            @if ($needsSetup)
                <x-ui.badge variant="warning">Needs setup</x-ui.badge>
            @endif
        </h2>
        <p class="dd-int-switch__desc">
            @if (! $integrationOn)
                Off: {{ Integrations::product($integration) }} are hidden and nothing runs. Saved credentials and data are kept.
            @elseif ($needsSetup)
                On, but the required settings are incomplete, so it is not working yet. Finish the Connection tab below.
            @else
                On. Turn it off to hide {{ Integrations::product($integration) }}; credentials and data are kept.
            @endif
        </p>
        @error('confirm')<p class="ui-error" role="alert">{{ $message }}</p>@enderror
    </div>
    <form method="POST" action="{{ route('admin.integrations.update', $integration) }}" class="dd-int-switch__form">
        @csrf
        <input type="hidden" name="enabled" value="{{ $integrationOn ? 0 : 1 }}">
        @if ($needsConfirm)
            <label class="dd-int-switch__confirm">
                <input type="checkbox" name="confirm" value="1" required>
                <span>I understand Domains, DNS, Hosting and SSL will disappear for everyone.</span>
            </label>
        @endif
        <button type="submit" class="dd-switch" role="switch" aria-checked="{{ $integrationOn ? 'true' : 'false' }}"
                aria-labelledby="int-switch-{{ $integration }}" title="{{ $integrationOn ? 'Turn off' : 'Turn on' }}"></button>
    </form>
</section>
