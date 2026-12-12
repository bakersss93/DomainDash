<?php

namespace Tests\Feature\Barracuda;

use App\Services\Barracuda\BarracudaUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BarracudaUrlTest extends TestCase
{
    #[DataProvider('good')]
    public function test_accepted_links(string $url): void
    {
        $this->assertTrue(BarracudaUrl::isBarracuda($url));
        $this->assertSame($url, BarracudaUrl::safeLink($url));
    }

    public static function good(): array
    {
        return [['https://app.barracudanetworks.com/alerts/1'], ['https://au.ess.barracudanetworks.com'], ['https://login.bts.barracudanetworks.com/token'], ['https://a.barracudanetworks.com:443/x']];
    }

    #[DataProvider('bad')]
    public function test_refused_links(?string $url): void
    {
        $this->assertFalse(BarracudaUrl::isBarracuda($url));
        $this->assertNull(BarracudaUrl::safeLink($url));
    }

    public static function bad(): array
    {
        return [
            ['http://app.barracudanetworks.com/x'], ['https://barracudanetworks.com/x'], ['https://evilbarracudanetworks.com/x'],
            ['https://barracudanetworks.com.evil.example/x'], ['https://app.barracudanetworks.com@evil.example/x'], ['https://user:p@app.barracudanetworks.com/'],
            ['https://app.barracudanetworks.com:8443/x'], ['javascript:alert(1)'], ['//app.barracudanetworks.com/x'], ['https://127.0.0.1/'],
            ['https://app.barracudanetworks.com\\@evil.example/'], ["https://app.barracudanetworks.com/x\r\nHost: evil"], [''], [null], ['https://x.example.com/?u=app.barracudanetworks.com'],
        ];
    }

    public function test_api_roots_and_token_urls(): void
    {
        $this->assertTrue(BarracudaUrl::isApiRoot('https://uk.api.barracudanetworks.com'));
        $this->assertTrue(BarracudaUrl::isApiRoot('https://uk.api.barracudanetworks.com/'));
        $this->assertFalse(BarracudaUrl::isApiRoot('https://uk.api.barracudanetworks.com/beta'));
        $this->assertFalse(BarracudaUrl::isApiRoot('https://uk.api.barracudanetworks.com/?x=1'));
        $this->assertTrue(BarracudaUrl::isTokenUrl('https://login.bts.barracudanetworks.com/token'));
        $this->assertFalse(BarracudaUrl::isTokenUrl('https://login.bts.barracudanetworks.com/token?x=1'));
        $this->assertFalse(BarracudaUrl::isTokenUrl('https://login.example.com/token'));
    }
}
