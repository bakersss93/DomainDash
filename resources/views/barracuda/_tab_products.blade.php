{{-- Email security / backup / other tab bodies. Needs $data, $tab (email|backup|other) and, for email, $showStats. --}}
@php
    $groups = \App\Services\Barracuda\BarracudaTabs::partition($data['reports']);
    $email = $data['email'];
@endphp
@if ($tab === 'email')
    @if ($showStats ?? true)
        <x-ui.card title="Email statistics" style="margin-bottom:1rem;">@include('barracuda._email')</x-ui.card>
    @endif
    @if (($showReports ?? true) && ($email['source'] ?? null) === 'egd')
        {{-- With the Email Gateway Defense API the statistics above are complete; show the report's email widgets as well. --}}
        @foreach ($groups['email'] as $g)
            <x-ui.card :title="$g['report']->title ?: $g['report']->label()" :description="$g['report']->label().' · last 30 days · updated '.($g['report']->synced_at?->diffForHumans() ?? 'never')" style="margin-bottom:1rem;">
                @include('barracuda._widgets', ['widgets' => $g['widgets']])
            </x-ui.card>
        @endforeach
    @endif
@else
    @forelse ($groups[$tab] as $g)
        <x-ui.card :title="$g['report']->title ?: $g['report']->label()" :description="$g['report']->label().' · last 30 days · updated '.($g['report']->synced_at?->diffForHumans() ?? 'never')" style="margin-bottom:1rem;">
            @include('barracuda._widgets', ['widgets' => $g['widgets']])
        </x-ui.card>
    @empty
        <x-ui.card title="{{ $tab === 'backup' ? 'Cloud-to-cloud backup' : 'Reports' }}">
            <x-ui.empty-state title="No report data yet" text="Barracuda has not returned figures for this product yet. They appear after the next update." />
        </x-ui.card>
    @endforelse
@endif
