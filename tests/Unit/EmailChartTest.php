<?php

namespace Tests\Unit;

use App\Services\Barracuda\EmailChart;
use PHPUnit\Framework\TestCase;

class EmailChartTest extends TestCase
{
    public function test_stopped_rate_counts_blocked_and_quarantined(): void
    {
        $this->assertSame(15.0, EmailChart::stoppedRate(['total' => 1000, 'actions' => ['blocked' => 100, 'quarantined' => 50]]));
        $this->assertSame(0.0, EmailChart::stoppedRate(['total' => 0, 'actions' => []]));
    }

    public function test_stacked_axis_has_four_even_intervals_covering_the_tallest_day(): void
    {
        $c = EmailChart::stacked(['2026-12-01' => ['blocked' => 40, 'deferred' => 3], '2026-12-02' => ['blocked' => 880, 'quarantined' => 20]]);
        $this->assertCount(5, $c['ticks']);
        $this->assertSame(0, $c['ticks'][0]);
        $this->assertGreaterThanOrEqual(900, $c['max']);
        $this->assertSame($c['max'], $c['ticks'][4]);
        $this->assertSame(43, $c['days'][0]['total']);
    }

    public function test_empty_series_is_safe_and_ranked_scales_to_largest(): void
    {
        $this->assertSame([], EmailChart::stacked([])['days']);
        $r = EmailChart::ranked(['spam' => 10, 'bad_url' => 5]);
        $this->assertSame(100.0, $r[0]['pct']);
        $this->assertSame('Bad url', $r[1]['label']);
        $this->assertSame(50.0, $r[1]['pct']);
    }
}
