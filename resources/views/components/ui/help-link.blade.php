@props(['article', 'label' => 'Setup guide', 'variant' => 'secondary', 'size' => 'md'])

{{--
  <x-ui.help-link article="integrations/microsoft-partner-connection" />
  Opens a Help article in a new tab. Rendered only when the signed-in user may read that article (integration
  articles need Administrator or the help.integrations.view permission), so nobody is sent to a 404.
--}}
@php
    [$helpCategory, $helpSlug] = array_pad(explode('/', (string) $article, 2), 2, '');
    $helpVisible = \App\Support\Help\HelpRepository::make()->find(auth()->user(), $helpCategory, $helpSlug) !== null;
@endphp
@if ($helpVisible)
    <x-ui.button :href="route('help.show', [$helpCategory, $helpSlug])" :variant="$variant" :size="$size" target="_blank" rel="noopener" {{ $attributes }}>{{ $label }}</x-ui.button>
@endif
