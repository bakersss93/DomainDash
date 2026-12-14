<?php

namespace Tests\Unit;

use App\Services\Barracuda\BarracudaTabs;
use PHPUnit\Framework\TestCase;

class BarracudaTabsTest extends TestCase
{
    private function product(string $code, string $category): object
    {
        return (object) ['product' => $code, 'category' => $category];
    }

    private function report(array $names): object
    {
        return (object) ['widgets' => array_map(fn ($n) => ['name' => $n, 'data' => [1]], $names)];
    }

    public function test_widgets_are_sorted_into_email_backup_and_other(): void
    {
        $g = BarracudaTabs::partition(collect([$this->report(['Inbound email by action', 'Cloud-to-Cloud Backup status', 'Restore activity', 'Security awareness score'])]));

        $this->assertSame(['Inbound email by action'], array_column($g['email'][0]['widgets'], 'name'));
        $this->assertSame(['Cloud-to-Cloud Backup status', 'Restore activity'], array_column($g['backup'][0]['widgets'], 'name'));
        $this->assertSame(['Security awareness score'], array_column($g['other'][0]['widgets'], 'name'));
    }

    public function test_only_relevant_tabs_are_offered_in_order(): void
    {
        $email = ['products' => collect([$this->product('EGD', 'EmailProtection')]), 'reports' => collect(), 'email' => null];
        $this->assertSame(['overview' => 'Overview', 'email' => 'Email security', 'requests' => 'Requests'], BarracudaTabs::available($email));

        $both = ['products' => collect([$this->product('EGD', 'EmailProtection'), $this->product('CCB', 'DataProtection')]), 'reports' => collect([$this->report(['Awareness score'])]), 'email' => null];
        $this->assertSame(['overview', 'email', 'backup', 'other', 'billing', 'requests'], array_keys(BarracudaTabs::available($both, ['billing' => true])));

        $none = ['products' => collect(), 'reports' => collect(), 'email' => null];
        $this->assertSame(['overview'], array_keys(BarracudaTabs::available($none, ['requests' => false])));
    }

    public function test_permissions_hide_statistics_and_report_tabs_and_unknown_tab_falls_back(): void
    {
        $data = ['products' => collect([$this->product('EGD', 'EmailProtection'), $this->product('CCB', 'DataProtection')]), 'reports' => collect([$this->report(['Awareness score'])]), 'email' => ['source' => 'egd']];
        $tabs = BarracudaTabs::available($data, ['stats' => false, 'reports' => false, 'requests' => false]);

        $this->assertSame(['overview'], array_keys($tabs));
        $this->assertSame('overview', BarracudaTabs::current('email', $tabs));
        $this->assertSame('overview', BarracudaTabs::current(null, $tabs));
        $this->assertSame('overview', BarracudaTabs::current('<script>', $tabs));
    }
}
