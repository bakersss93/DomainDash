{{-- Needs $data['reports'] keyed by report name. --}}
@forelse ($data['reports'] as $report)
    <x-ui.card :title="$report->title ?: $report->label()" :description="$report->label().' · last 30 days · updated '.($report->synced_at?->diffForHumans() ?? 'never')" style="margin-bottom:1rem;">
        @include('barracuda._widgets', ['widgets' => (array) $report->widgets])
    </x-ui.card>
@empty
    <x-ui.card title="Reports">
        <x-ui.empty-state title="No reports yet" text="Reports are not available for this account yet. They appear after the next update." />
    </x-ui.card>
@endforelse
