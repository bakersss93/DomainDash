{{-- Needs $tabs (key => label), $tab (current key) and $tabUrl (fn(string $key): string). --}}
<nav class="dd-tabs" aria-label="Barracuda product areas" style="margin-bottom:1rem;">
    @foreach ($tabs as $key => $label)
        <a class="dd-tabs__tab dd-tabs__tab--link" href="{{ $tabUrl($key) }}" aria-selected="{{ $key === $tab ? 'true' : 'false' }}" @if ($key === $tab) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
