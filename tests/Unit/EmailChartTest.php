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

    public function test_range_is_limited_to_offered_values_the_data_covers(): void
    {
        $this->assertSame(14, EmailChart::range('14', 30));
        $this->assertSame(30, EmailChart::range('99', 30));
        $this->assertSame(14, EmailChart::range(null, 14));
        $this->assertSame(7, EmailChart::range('30', 7));
    }

    public function test_window_recomputes_totals_and_threats_for_the_latest_days(): void
    {
        $dir = [
            'daily' => ['2026-12-01' => ['allowed' => 90, 'blocked' => 10], '2026-12-02' => ['allowed' => 50, 'quarantined' => 5], '2026-12-03' => ['allowed' => 40, 'blocked' => 2]],
            'threat_daily' => ['2026-12-01' => ['spam' => 10], '2026-12-02' => ['virus' => 5], '2026-12-03' => ['spam' => 2]],
            'threats' => ['spam' => 12, 'virus' => 5],
        ];
        $w = EmailChart::window($dir, 2);
        $this->assertSame(97, $w['total']);
        $this->assertSame(2, $w['actions']['blocked']);
        $this->assertSame(['virus' => 5, 'spam' => 2], $w['threats']);
        $this->assertTrue($w['threats_exact']);
        $this->assertFalse(EmailChart::window(['daily' => $dir['daily'], 'threats' => $dir['threats']], 2)['threats_exact']);
    }

    public function test_previous_window_and_delta(): void
    {
        $daily = [];
        for ($i = 1; $i <= 14; $i++) {
            $daily[sprintf('2026-12-%02d', $i)] = ['allowed' => $i <= 7 ? 10 : 20, 'blocked' => 1];
        }
        $dir = ['daily' => $daily];

        $prev = EmailChart::previous($dir, 7);
        $this->assertSame(70, $prev['actions']['allowed']);
        $this->assertNull(EmailChart::previous($dir, 14));       // not enough history to compare
        $this->assertSame(['pct' => 100.0, 'dir' => 'up'], EmailChart::delta(140, 70));
        $this->assertNull(EmailChart::delta(5, 0));
        $this->assertSame('flat', EmailChart::delta(5, 5)['dir']);
    }

    public function test_spark_points(): void
    {
        $this->assertSame('', EmailChart::sparkPoints([5]));
        $pts = explode(' ', EmailChart::sparkPoints([0, 10, 5]));
        $this->assertCount(3, $pts);
        $this->assertStringStartsWith('0,', $pts[0]);
        $this->assertSame([3, 0, 0], EmailChart::dailySeries(['a' => ['blocked' => 2, 'quarantined' => 1], 'b' => [], 'c' => ['x' => 0]], 'total'));
    }
}
