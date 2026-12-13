{{-- Certificate information. $info comes from App\Services\Saml\CertificateInfo::describe() (parsed from the certificate itself). --}}
@if ($info)
    <div class="sso-cert">
        <div class="sso-cert__head">
            <strong>Certificate information</strong>
            @if ($info['expired'])
                <span class="ui-badge ui-badge--danger">Expired</span>
            @elseif ($info['expiring'])
                <span class="ui-badge ui-badge--warning">Expires in {{ $info['days_left'] }} {{ \Illuminate\Support\Str::plural('day', $info['days_left']) }}</span>
            @else
                <span class="ui-badge ui-badge--success">Valid, {{ $info['days_left'] }} days left</span>
            @endif
        </div>
        @if ($info['expired'])
            <p class="sso-cert__warn">This certificate has expired: sign-in will fail until you import the current one.</p>
        @elseif ($info['expiring'])
            <p class="sso-cert__warn">This certificate expires within {{ \App\Services\Saml\CertificateInfo::WARN_DAYS }} days. Add the new one as the second certificate before Entra switches over.</p>
        @endif
        <dl>
            <dt>Subject</dt><dd>{{ $info['subject'] }}</dd>
            <dt>Issuer</dt><dd>{{ $info['issuer'] }}</dd>
            <dt>Serial number</dt><dd class="sso-mono">{{ $info['serial'] }}</dd>
            <dt>Signature algorithm</dt><dd>{{ $info['algorithm'] }}</dd>
            <dt>Valid from</dt><dd>{{ $info['valid_from']->timezone(config('app.timezone'))->format('D, j M Y H:i T') }}</dd>
            <dt>Valid to</dt><dd>{{ $info['valid_to']->timezone(config('app.timezone'))->format('D, j M Y H:i T') }}</dd>
            <dt>SHA-1 thumbprint</dt><dd class="sso-mono">{{ $info['sha1'] }}</dd>
            <dt>SHA-256 thumbprint</dt><dd class="sso-mono">{{ $info['sha256'] }}</dd>
        </dl>
    </div>
@else
    <p class="ui-error" role="alert">This is not a readable X.509 certificate. Use the Base64 (.cer) export from Entra.</p>
@endif
