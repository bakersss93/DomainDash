<?php

namespace Tests\Unit;

use App\Services\Barracuda\BarracudaWidgets;
use PHPUnit\Framework\TestCase;

class BarracudaWidgetClassifyTest extends TestCase
{
    public function test_shapes_are_recognised_and_unclear_ones_stay_tables(): void
    {
        $this->assertSame('kpi', BarracudaWidgets::classify(['data' => [['score' => 82]]])['kind']);
        $this->assertSame('kpi', BarracudaWidgets::classify(['data' => [7]])['kind']);

        $ranked = BarracudaWidgets::classify(['data' => [['recipient' => 'a@x', 'blocked' => 10], ['recipient' => 'b@x', 'blocked' => 40]]]);
        $this->assertSame('ranked', $ranked['kind']);
        $this->assertSame('b@x', $ranked['items'][0]['label']);
        $this->assertSame(100.0, $ranked['items'][0]['pct']);
        $this->assertSame(25.0, $ranked['items'][1]['pct']);

        $line = BarracudaWidgets::classify(['data' => [['day' => '2026-12-02', 'n' => 3], ['day' => '2026-12-01', 'n' => 1], ['day' => '2026-12-03', 'n' => 2]]]);
        $this->assertSame('timeline', $line['kind']);
        $this->assertSame('2026-12-01', $line['series'][0]['label']);

        $this->assertSame('table', BarracudaWidgets::classify(['data' => [['a' => 'x', 'b' => 1, 'c' => 2], ['a' => 'y', 'b' => 3, 'c' => 4]]])['kind']);
        $this->assertSame('table', BarracudaWidgets::classify(['data' => []])['kind']);
        $this->assertSame('table', BarracudaWidgets::classify(['data' => [['m' => 'x', 'n' => -1], ['m' => 'y', 'n' => 2]]])['kind']);   // negatives are not shares
    }
}
