@php
    $branding = \App\Models\Setting::get('branding', []);
    $logoPath = $branding['logo'] ?? null;
    $logoUrl = $logoPath ? \Illuminate\Support\Facades\Storage::url($logoPath) : asset('images/domaindash-mark.svg');
@endphp

<div class="flex flex-col items-center mb-2">
    <img
        src="{{ $logoUrl }}"
        alt="{{ config('app.name', 'DomainDash') }} logo"
        class="h-20 w-auto rounded-xl"
    >
    @php $loginBg = \App\Support\Branding::loginBackground(); @endphp
    <span class="mt-3 text-sm font-semibold tracking-wide uppercase {{ $loginBg ? '' : 'text-muted' }}" @if ($loginBg) style="color:{{ $loginBg['text'] }};" @endif>{{ \App\Support\Branding::companyName() }}</span>
</div>
