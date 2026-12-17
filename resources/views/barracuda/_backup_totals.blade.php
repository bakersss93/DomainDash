{{-- Staff: backups per platform for the last 7 / 30 / 90 days. Needs $backupTotals (BackupTotals::forAccount). --}}
@php
    $cols = [7, 30, 90];
    $platforms = collect($backupTotals)->flatMap(fn ($r) => array_keys($r['sources']))->unique()->values()->all();
    usort($platforms, fn ($a, $b) => ($backupTotals[30]['sources'][$b] ?? 0) <=> ($backupTotals[30]['sources'][$a] ?? 0));
    $peak = max(1, ...array_map(fn ($c) => $backupTotals[$c]['total'] ?? 0, $cols));
@endphp
<x-ui.card title="Backups by platform" description="Number of backups completed per platform. Barracuda reports 7, 30 and 90 day windows, not single days. Data size is shown exactly as Barracuda returns it; its unit is not documented." style="margin-bottom:1rem;">
    @if ($backupTotals === [])
        <x-ui.empty-state title="No backup totals yet" text="They appear after the next sync, once Barracuda returns the Backups by source report for this account." />
    @else
        <div class="ui-stat-grid" style="margin-bottom:1rem;">
            @foreach ($cols as $c)
                @if (isset($backupTotals[$c]))
                    <x-ui.stat :label="'Last '.$c.' days'" :value="number_format($backupTotals[$c]['total'])" :hint="$backupTotals[$c]['size'] !== null ? 'Data size as reported: '.number_format($backupTotals[$c]['size']) : 'Backups completed'" />
                @endif
            @endforeach
        </div>
        <x-ui.table>
            <thead><tr><th>Platform</th>@foreach ($cols as $c)<th class="is-numeric">{{ $c }} days</th>@endforeach<th style="width:30%;">Share (30 days)</th></tr></thead>
            <tbody>
                @foreach ($platforms as $p)
                    @php $share = ($backupTotals[30]['total'] ?? 0) > 0 ? round(($backupTotals[30]['sources'][$p] ?? 0) / $backupTotals[30]['total'] * 100, 1) : 0; @endphp
                    <tr>
                        <td>{{ $p }}</td>
                        @foreach ($cols as $c)<td class="is-numeric">{{ isset($backupTotals[$c]) ? number_format($backupTotals[$c]['sources'][$p] ?? 0) : '—' }}</td>@endforeach
                        <td><span class="dd-rank__track" title="{{ $share }}% of 30 day backups"><span class="dd-rank__fill" style="width:{{ $share }}%"></span></span></td>
                    </tr>
                @endforeach
            </tbody>
        </x-ui.table>
    @endif
</x-ui.card>
