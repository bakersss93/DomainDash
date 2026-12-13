@php $ss = \App\Services\Auth\SessionPolicy::settings(); @endphp
<form method="POST" action="{{ route('admin.settings.sessions') }}">
    @csrf
    <x-ui.card title="Sign-in sessions" description="How long a signed-in session lasts, for everyone who signs in (password, Microsoft or two-factor). Staff and clients have separate limits. Whichever limit is reached first ends the session.">
        <x-slot name="actions"><x-ui.help-link article="security/users-roles-permissions-mfa" size="sm" /></x-slot>
        @foreach (['staff' => ['Staff', 'Administrators, technicians and every other internal role.'], 'client' => ['Clients', 'Client portal users.']] as $audience => [$label, $who])
            <fieldset class="dd-set-group" style="border:0;padding:0;margin:0 0 1.25rem;">
                <legend class="ui-label" style="font-weight:600;margin-bottom:.5rem;">{{ $label }} <small class="dd-set-help" style="font-weight:400;">{{ $who }}</small></legend>
                <div class="dd-set-form">
                    <x-settings.input :label="'Idle timeout (minutes)'" :name="$audience.'[idle_minutes]'" type="number" :value="$ss[$audience]['idle_minutes']" min="5" max="1440" help="Signed out after this long with no activity. Between 5 and 1440 (24 hours)." />
                    <x-settings.input :label="'Maximum session length (hours)'" :name="$audience.'[max_hours]'" type="number" :value="$ss[$audience]['max_hours']" min="0" max="8760" help="Signed out this long after signing in, even if the person is active. 0 means no limit." />
                    <x-settings.input :label="'Keep me logged in for up to (days)'" :name="$audience.'[remember_days]'" type="number" :value="$ss[$audience]['remember_days']" min="1" max="90" help="How long a Keep me logged in sign-in is honoured after a browser restart. 1 to 90." />
                    <div class="dd-set-field">
                        <x-settings.check :label="'Allow Keep me logged in'" :name="$audience.'[remember_enabled]'" :checked="$ss[$audience]['remember_enabled']" help="Off: the choice is ignored and any existing remembered sign-in stops working." />
                    </div>
                </div>
            </fieldset>
        @endforeach
        <p class="ui-help">Open tabs that only poll in the background (notifications, sync status) do not count as activity. People are warned two minutes before the idle timeout and can choose Stay signed in. Sign-ins with Microsoft also end after the re-sign-in window under <a href="{{ route('admin.sso.index') }}">Single sign-on</a>; the shorter limit wins.</p>
        <x-slot name="footer">
            <div class="dd-set-actions">
                <x-ui.button type="submit">Save session settings</x-ui.button>
            </div>
        </x-slot>
    </x-ui.card>
</form>
