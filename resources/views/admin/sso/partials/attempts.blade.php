{{-- Administrator-only: the route group is role:Administrator. Group object IDs and UPNs are staff-only data. --}}
<x-ui.card title="Last sign-in attempts" description="The last {{ \App\Services\Saml\SamlDiagnostics::KEEP }} sign-ins through this connection, successful or not, with the group IDs Microsoft sent. Use it to see why someone was refused. The sign-in response itself is never stored.">
    @forelse ($attempts as $a)
        @php
            /** @var \App\Models\SamlLoginDiagnostic $d */
            $d = $a['row'];
            $reasonLabels = [
                'success' => 'Signed in', 'mfa_pending' => 'Accepted, local MFA pending', 'no_group_match' => 'No group matched',
                'groups_overage' => 'Too many groups (overage)', 'tenant_mismatch' => 'Different Entra tenant', 'domain_not_allowed' => 'Email domain not allowed',
                'no_email' => 'No email address received', 'jit_disabled' => 'Account not set up', 'inactive' => 'Account disabled',
                'sso_not_enabled' => 'Microsoft sign-in not enabled for the user', 'client_user_on_staff_connection' => 'Client account refused',
                'microsoft_linked_user' => 'Linked to client Microsoft sign-in', 'already_linked' => 'Already linked elsewhere', 'wrong_connection' => 'Linked to another connection',
                'reauth_stale' => 'Microsoft reused an old sign-in', 'authn_instant_missing' => 'Microsoft did not say when you signed in',
                'invalid_response' => 'Response failed validation', 'unknown_request' => 'Sign-in not started here / expired',
            ];
        @endphp
        <div class="sso-attempt">
            <div class="sso-attempt__head">
                <x-ui.badge :variant="$d->isSuccess() ? 'success' : 'danger'">{{ $d->isSuccess() ? 'Success' : 'Refused' }}</x-ui.badge>
                <strong>{{ $d->email ?: 'Unknown user' }}</strong>
                <span class="sso-attempt__meta">{{ $d->occurred_at?->format('Y-m-d H:i:s') }} &middot; {{ $reasonLabels[$d->reason] ?? $d->reason }} <span class="sso-mono">({{ $d->reason }})</span></span>
            </div>
            <div class="sso-attempt__meta">
                NameID: <span class="sso-mono">{{ $d->name_id ?: 'none' }}</span> &middot; Tenant: <span class="sso-mono">{{ $d->tenant_id ?: 'none' }}</span>
                &middot; AuthnInstant: <span class="sso-mono">{{ $d->authn_instant ? $d->authn_instant->format('Y-m-d H:i:s') : 'none' }}</span>
                @if (! empty($d->roles)) &middot; Roles: {{ implode(', ', $d->roles) }}@endif
                @if ($d->groups_claim_source === 'role') &middot; groups arrived in the role claim @endif
            </div>
            @if (! $d->groups_claim_present && ! $d->groups_overage && $d->tenant_id)
                <div class="ui-help">No groups claim received.</div>
            @elseif (! empty($a['received']))
                <div class="sso-groups" aria-label="Group claim values received">
                    @foreach ($a['received'] as $g)
                        <span class="sso-group @if ($g['matched']) sso-group--match @endif" @if ($g['matched']) title="Matches a mapping line" @endif>@if ($g['matched'])&#10003; @endif{{ $g['value'] }}</span>
                    @endforeach
                </div>
                <div class="ui-help">{{ count($a['matched']) }} of {{ count($a['received']) }} received group value(s) match the current group mapping.</div>
            @endif
            @if ($a['hint'])
                <x-ui.alert variant="warning">{{ $a['hint'] }}</x-ui.alert>
            @endif
        </div>
    @empty
        <p class="ui-help">No sign-in attempts yet. Use <strong>Test sign-in</strong> above, then reload this page.</p>
    @endforelse
</x-ui.card>
