@props(['title' => 'Steps in Microsoft Entra', 'open' => false, 'summary' => 'Show the checklist'])

{{-- Collapsible numbered checklist card. Slot: <li> items. Open by default when $open (for example until configured). --}}
<x-ui.card :title="$title">
    <details class="dd-steps" @if ($open) open @endif>
        <summary>{{ $summary }}</summary>
        <ol class="dd-steps__list">{{ $slot }}</ol>
    </details>
</x-ui.card>

@once
    <style>
        .dd-steps > summary { cursor: pointer; font-weight: 600; font-size: var(--dd-text-sm); }
        .dd-steps__list { list-style: decimal outside; margin: .75rem 0 0; padding-left: 1.25rem; display: grid; gap: .375rem; font-size: var(--dd-text-sm); color: var(--dd-text); }
        .dd-steps__list li::marker { color: var(--dd-accent-text); font-weight: 600; }
        .dd-steps__list ul { margin: .25rem 0 0; padding-left: 1.1rem; list-style: disc; }
    </style>
@endonce
