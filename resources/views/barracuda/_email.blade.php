{{-- Needs $data['email'] (source, egd, widgets, synced_at, domains) or null. --}}
@php $email = $data['email']; $labels = ['allowed' => 'Delivered', 'blocked' => 'Blocked', 'quarantined' => 'Quarantined', 'deferred' => 'Deferred']; @endphp
@if ($email === null)
    <x-ui.empty-state title="Email statistics are not available for this account" text="Barracuda does not provide email figures for this account yet. If you expected them, ask your support team." />
@elseif ($email['source'] === 'egd')
    @php
        $avail = (int) $email['egd']['count'];
        $days = \App\Services\Barracuda\EmailChart::range(request()->query('range'), $avail);
        $in = \App\Services\Barracuda\EmailChart::window($email['egd']['inbound'], $days);
        $out = \App\Services\Barracuda\EmailChart::window($email['egd']['outbound'], $days);
        $outbound = request()->query('dir') === 'outbound';
        $prev = \App\Services\Barracuda\EmailChart::previous($outbound ? $email['egd']['outbound'] : $email['egd']['inbound'], $days);
        $ec = \App\Services\Barracuda\EmailChart::class;
        $prevStopped = $prev ? ($prev['actions']['blocked'] + $prev['actions']['quarantined']) : null;
        $prevRate = $prev && $prev['total'] > 0 ? $ec::stoppedRate($prev) : null;
        $main = $outbound ? $out : $in;
        $inDaily = $main['daily'] ?? [];
        $outDaily = ($outbound ? $in : $out)['daily'] ?? [];
        $mainRaw = $outbound ? $email['egd']['outbound'] : $email['egd']['inbound'];
        $rate = \App\Services\Barracuda\EmailChart::stoppedRate($main);
        $chartSeries = $outbound ? ['allowed', 'blocked', 'quarantined', 'deferred'] : \App\Services\Barracuda\EmailChart::SERIES;
        $chart = \App\Services\Barracuda\EmailChart::stacked($main['daily'] ?? [], $chartSeries);
        $threats = \App\Services\Barracuda\EmailChart::ranked($main['threats'] ?? []);
        $colours = ['allowed' => 'var(--dd-accent)', 'blocked' => 'var(--dd-danger)', 'quarantined' => 'var(--dd-warning)', 'deferred' => 'var(--dd-info)'];
        $names = ['allowed' => 'Delivered', 'blocked' => 'Blocked', 'quarantined' => 'Quarantined', 'deferred' => 'Deferred'];
        // Only series that have mail in this window (an outbound chart has no blocked/quarantined/deferred legend of zeros).
        $chartSeries = array_values(array_filter($chartSeries, fn ($k) => ($main['actions'][$k] ?? 0) > 0));
        $chart = \App\Services\Barracuda\EmailChart::stacked($main['daily'] ?? [], $chartSeries ?: \App\Services\Barracuda\EmailChart::SERIES);
        $names = array_intersect_key($names, array_flip($chartSeries));
        $hasChart = $chartSeries !== [] && $chart['days'] !== [];
        $chartTitle = $outbound ? 'Outbound mail each day' : 'Blocked, quarantined and deferred mail each day';
    @endphp
    <div class="dd-emrange">
        <p class="ui-muted" style="font-size:var(--dd-text-sm);margin:0;">{{ $outbound ? 'Outbound' : 'Inbound' }} email for the last {{ $days }} days, from Email Gateway Defense{{ $email['synced_at'] ? ', updated '.$email['synced_at']->diffForHumans() : '' }}.</p>
        <div class="dd-emrange__opts" role="group" aria-label="Mail direction">
            <a href="{{ request()->fullUrlWithQuery(['dir' => 'inbound']) }}" class="ui-btn ui-btn--sm {{ ! $outbound ? 'ui-btn--primary' : 'ui-btn--secondary' }}" @if (! $outbound) aria-current="true" @endif>Inbound</a>
            <a href="{{ request()->fullUrlWithQuery(['dir' => 'outbound']) }}" class="ui-btn ui-btn--sm {{ $outbound ? 'ui-btn--primary' : 'ui-btn--secondary' }}" @if ($outbound) aria-current="true" @endif>Outbound</a>
        </div>
        <div class="dd-emrange__opts" role="group" aria-label="Date range">
            @foreach (\App\Services\Barracuda\EmailChart::RANGES as $r)
                @if ($r <= max($avail, 7))<a href="{{ request()->fullUrlWithQuery(['range' => $r]) }}" class="ui-btn ui-btn--sm {{ $r === $days ? 'ui-btn--primary' : 'ui-btn--secondary' }}" @if ($r === $days) aria-current="true" @endif>{{ $r }} days</a>@endif
            @endforeach
        </div>
    </div>
    <div class="ui-stat-grid" style="margin-bottom:1.25rem;">
        <x-ui.stat :label="$outbound ? 'Emails sent' : 'Emails received'" :value="number_format($main['total'])" :hint="$outbound ? 'Outbound' : 'Inbound'">
            @include('barracuda._spark', ['points' => $ec::sparkPoints($ec::dailySeries($inDaily, 'total')), 'delta' => $ec::delta($main['total'], $prev['total'] ?? null), 'good' => null])
        </x-ui.stat>
        <x-ui.stat label="Delivered" :value="number_format($main['actions']['allowed'] ?? 0)" :hint="$outbound ? 'Sent on to recipients' : 'Reached your inboxes'">
            @include('barracuda._spark', ['points' => $ec::sparkPoints($ec::dailySeries($inDaily, 'allowed')), 'delta' => $ec::delta($main['actions']['allowed'] ?? 0, $prev['actions']['allowed'] ?? null), 'good' => null])
        </x-ui.stat>
        @if (! $outbound || $rate > 0)
        <x-ui.stat label="Stopped" :value="$rate.'%'" :hint="number_format(($main['actions']['blocked'] ?? 0) + ($main['actions']['quarantined'] ?? 0)).' blocked or quarantined'" :variant="$rate > 0 ? 'warning' : null">
            @include('barracuda._spark', ['points' => $ec::sparkPoints($ec::dailySeries($inDaily, 'stopped')), 'delta' => $prevRate === null ? null : $ec::delta($rate, $prevRate), 'good' => null])
        </x-ui.stat>
        @endif
        <x-ui.stat :label="$outbound ? 'Received by you' : 'Sent by you'" :value="number_format(($outbound ? $in : $out)['total'])" :hint="$outbound ? 'Inbound' : 'Outbound'">
            @include('barracuda._spark', ['points' => $ec::sparkPoints($ec::dailySeries($outDaily, 'total')), 'delta' => null, 'good' => null])
        </x-ui.stat>
    </div>

    @if (! $hasChart)
        <x-ui.empty-state :title="$outbound ? 'No outbound mail in this period' : 'No mail was blocked, quarantined or deferred in this period'" text="Try a longer date range." />
    @else
        @php
            $payload = [
                'series' => $chartSeries, 'names' => $names, 'colours' => $colours, 'title' => $chartTitle,
                'days' => array_map(fn ($d) => $d + ['allowed' => (int) (($main['daily'][$d['day']]['allowed'] ?? 0))], $chart['days']),
                'threats' => $main['threats_exact'] ? collect($mainRaw['threat_daily'] ?? [])->reduce(function ($c, $day, $date) {
                    foreach ($day as $t => $n) { $c[ucfirst(str_replace('_', ' ', (string) $t))][$date] = (int) $n; }
                    return $c;
                }, []) : [],
            ];
        @endphp
        <script type="application/json" id="dd-emdata">{!! json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) !!}</script>
        <figure class="dd-emchart" aria-labelledby="emchart-title" data-dd-chart="dd-emdata">
            <figcaption id="emchart-title" class="dd-emchart__title">{{ $chartTitle }}</figcaption>
            <ul class="dd-emchart__legend">
                @foreach ($names as $k => $n)<li data-dd-series="{{ $k }}"><span class="dd-emchart__swatch" style="background:{{ $colours[$k] }}"></span>{{ $n }} <strong>{{ number_format($main['actions'][$k] ?? 0) }}</strong></li>@endforeach
            </ul>
            <div class="dd-emchart__plot" role="img" aria-label="{{ $chartTitle }}, {{ count($chart['days']) }} days. Expand View as a table for exact figures.">
                <div class="dd-emchart__axis" aria-hidden="true">@foreach (array_reverse($chart['ticks']) as $t)<span>{{ number_format($t) }}</span>@endforeach</div>
                <div class="dd-emchart__bars">
                    @foreach ($chart['days'] as $d)
                        <div class="dd-emchart__col" title="{{ $d['label'] }}: {{ collect($chartSeries)->map(fn ($k) => $d[$k].' '.strtolower($names[$k]))->implode(', ') }}">
                            <div class="dd-emchart__stack" style="height:{{ round($d['total'] / max(1, $chart['max']) * 100, 2) }}%">
                                @foreach ($chartSeries as $s)@if ($d[$s] > 0)<span style="flex:{{ $d[$s] }};background:{{ $colours[$s] }}"></span>@endif @endforeach
                            </div>
                            <span class="dd-emchart__x">{{ $loop->first || $loop->last || $loop->iteration % 5 === 0 ? $d['label'] : '' }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
            <details class="dd-emchart__data"><summary>View as a table</summary>
                <x-ui.table>
                    <thead><tr><th>Day</th>@foreach ($chartSeries as $k)<th class="is-numeric">{{ $names[$k] }}</th>@endforeach</tr></thead>
                    <tbody>@foreach (array_reverse($chart['days']) as $d)<tr><td>{{ $d['label'] }}</td>@foreach ($chartSeries as $k)<td class="is-numeric">{{ number_format($d[$k]) }}</td>@endforeach</tr>@endforeach</tbody>
                </x-ui.table>
            </details>
        </figure>
    @endif

    @if ($threats !== [])
        <h3 class="dd-emchart__title" style="margin-top:1.5rem;">Why mail was stopped{{ $main['threats_exact'] ? '' : ' (whole period; refreshes on next sync)' }}</h3>
        <ul class="dd-rank">
            @foreach ($threats as $t)
                <li @if ($main['threats_exact']) data-dd-threat="{{ $t['label'] }}" data-dd-for="dd-emdata" @endif><span class="dd-rank__label">{{ $t['label'] }}</span><span class="dd-rank__track"><span class="dd-rank__fill" style="width:{{ $t['pct'] }}%"></span></span><span class="dd-rank__value">{{ number_format($t['value']) }}</span></li>
            @endforeach
        </ul>
    @endif
    @if (! empty($email['domains']))
        <p class="ui-muted" style="font-size:var(--dd-text-sm);margin-top:1rem;">Protected domains: {{ collect($email['domains'])->pluck('name')->take(12)->implode(', ') }}{{ count($email['domains']) > 12 ? ' and '.(count($email['domains']) - 12).' more' : '' }}.</p>
    @endif
@else
    <p class="ui-muted" style="font-size:var(--dd-text-sm);margin-bottom:1rem;">From the Barracuda Value report (last 30 days){{ $email['synced_at'] ? ', updated '.$email['synced_at']->diffForHumans() : '' }}.</p>
    @include('barracuda._widgets', ['widgets' => $email['widgets']])
@endif
