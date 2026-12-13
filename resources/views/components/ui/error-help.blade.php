@props(['article' => null, 'label' => 'Open the setup guide'])
{{-- "Open the setup guide" link after an error message. Article defaults to the flashed 'error_help' key. Permission-gated. --}}
@php $helpArticle = $article ?? session('error_help'); @endphp
@if ($helpArticle)
    <x-ui.help-link :article="$helpArticle" :label="$label" variant="ghost" size="sm" />
@endif
