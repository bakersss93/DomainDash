<?php

namespace Tests\Feature\Barracuda;

use App\Services\Barracuda\BarracudaClient;
use App\Services\Barracuda\BarracudaException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class BarracudaClientTest extends BarracudaTestCase
{
    public function test_token_request_is_a_form_post_with_user_agent_and_credentials_in_the_body(): void
    {
        $this->fakeApi();
        app(BarracudaClient::class)->childAccounts();

        Http::assertSent(function (Request $r) {
            if (! str_ends_with($r->url(), '/b1/v1/authorization/token')) {
                return false;
            }

            return $r->method() === 'POST'
                && str_contains($r->header('Content-Type')[0] ?? '', 'application/x-www-form-urlencoded')
                && $r->header('User-Agent')[0] !== '' && str_ends_with($r->header('User-Agent')[0], '-DomainDash/1.0')
                && $r->header('Authorization') === []   // HTTP Basic is not supported by Barracuda
                && $r->data() === ['grant_type' => 'client_credentials', 'client_id' => 'client-id-1', 'client_secret' => $this->secret];
        });
    }

    public function test_every_data_request_carries_user_agent_and_bearer_token_and_only_the_fixed_host(): void
    {
        $this->fakeApi();
        $api = app(BarracudaClient::class);
        $api->childAccounts();
        $api->productState('1001');
        $api->alerts('1001');
        $api->reportData('1001', 'ValueReport');

        Http::assertSentCount(5);
        Http::assertSent(fn (Request $r) => $r->hasHeader('User-Agent') && ! str_contains($r->url(), 'beta/alerts') && parse_url($r->url(), PHP_URL_HOST) === 'data.barracudanetworks.com'
            && (str_contains($r->url(), 'authorization/token') || $r->header('Authorization')[0] === 'Bearer tok-abc'));
    }

    public function test_token_is_cached_encrypted_and_reused(): void
    {
        $this->fakeApi();
        $api = app(BarracudaClient::class);
        $api->childAccounts();
        $api->productState('1001');

        $tokenCalls = collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'authorization/token'))->count();
        $this->assertSame(1, $tokenCalls);

        $key = 'barracuda-one-token:'.hash('sha256', 'client-id-1|'.$this->secret);
        $this->assertNotSame('tok-abc', \Illuminate\Support\Facades\Cache::get($key));
        $this->assertSame('tok-abc', \Illuminate\Support\Facades\Crypt::decryptString(\Illuminate\Support\Facades\Cache::get($key)));
    }

    public function test_child_accounts_parse_with_null_names_and_skip_bad_ids(): void
    {
        $this->fakeApi([self::BASE.'/v1/accounts/999/child-accounts' => Http::response([['id' => 1002, 'name' => null], ['id' => 'x"; drop', 'name' => 'Evil'], ['id' => 1003, 'name' => 'Gamma']])]);

        $this->assertSame([['id' => '1002', 'name' => 'Account 1002'], ['id' => '1003', 'name' => 'Gamma']], app(BarracudaClient::class)->childAccounts());
    }

    public function test_alerts_follow_the_cursor_and_unsafe_deep_links_are_dropped(): void
    {
        $page = fn (array $alerts, bool $next, ?string $cursor) => Http::response(['hasNextPage' => $next, 'endCursor' => $cursor, 'alerts' => $alerts]);
        $a = fn (string $link) => ['alertTime' => '2026-12-10T10:00:00Z', 'alertSeverity' => 'Low', 'description' => 'd', 'deepLinkUrl' => $link];
        $this->fakeApi([self::BASE.'/v1/alerts*' => Http::sequence()
            ->push(['hasNextPage' => true, 'endCursor' => 'c1', 'alerts' => [$a('https://app.barracudanetworks.com/ok'), $a('https://evil.example.com/x')]])
            ->push(['hasNextPage' => false, 'endCursor' => null, 'alerts' => [$a('http://app.barracudanetworks.com/plain'), $a('https://evilbarracudanetworks.com/x')]])]);

        $alerts = app(BarracudaClient::class)->alerts('1001', 'LAST_7_DAYS');

        $this->assertCount(4, $alerts);
        $this->assertSame(['https://app.barracudanetworks.com/ok', null, null, null], array_column($alerts, 'link'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'afterCursor=c1') && str_contains($r->url(), 'relativeDateRange=LAST_7_DAYS'));
    }

    public function test_invalid_ranges_and_account_ids_never_reach_the_network(): void
    {
        $this->fakeApi();
        $api = app(BarracudaClient::class);
        foreach ([fn () => $api->alerts('1001', 'LAST_6_MONTHS'), fn () => $api->productState('1/../x'), fn () => $api->reportData('1001', 'Other')] as $call) {
            try {
                $call();
                $this->fail('expected exception');
            } catch (BarracudaException) {
                $this->assertTrue(true);
            }
        }
        Http::assertNothingSent();
    }

    public function test_errors_are_sanitised_and_contain_no_secret_or_raw_body(): void
    {
        $this->fakeApi([self::BASE.'/v1/product-state/*' => Http::response(['code' => 'forbidden<script>', 'message' => 'internal '.$this->secret, 'traceId' => 'T1'], 403)]);

        try {
            app(BarracudaClient::class)->productState('1001');
            $this->fail('expected exception');
        } catch (BarracudaException $e) {
            $this->assertSame('forbidden', $e->reason);
            $this->assertSame(403, $e->status);
            $this->assertStringNotContainsString($this->secret, $e->getMessage());
            $this->assertStringNotContainsString('<script>', $e->getMessage());
        }
    }

    public function test_bad_credentials_give_a_clear_message_without_the_secret(): void
    {
        $this->fakeApi([self::BASE.'/v1/authorization/token' => Http::response(['error' => 'invalid_client'], 401)]);

        try {
            app(BarracudaClient::class)->childAccounts();
            $this->fail('expected exception');
        } catch (BarracudaException $e) {
            $this->assertSame('token_failed', $e->reason);
            $this->assertStringContainsString('rejected', $e->getMessage());
            $this->assertStringNotContainsString($this->secret, $e->getMessage());
        }
    }

    public function test_redirects_are_not_followed(): void
    {
        $this->fakeApi([self::BASE.'/v1/product-state/*' => Http::response('', 302, ['Location' => 'https://evil.example.com/steal'])]);

        $this->expectException(BarracudaException::class);
        try {
            app(BarracudaClient::class)->productState('1001');
        } finally {
            Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.example.com'));
        }
    }

    public function test_retry_after_header_is_read_and_capped(): void
    {
        $policy = (new class {
            use \App\Services\Barracuda\RetriesTransientFailures;

            public function get(): array
            {
                return $this->retryPolicy();
            }
        })->get();
        $mk = fn (string $after) => new \Illuminate\Http\Client\RequestException(new \Illuminate\Http\Client\Response(new \GuzzleHttp\Psr7\Response(429, ['Retry-After' => $after])));

        $this->assertSame(2000, ($policy['sleepMilliseconds'])(1, $mk('2')));
        $this->assertSame(5000, ($policy['sleepMilliseconds'])(1, $mk('600')));
        $this->assertSame(300, ($policy['sleepMilliseconds'])(1, $mk('soon')));
        $this->assertSame(1200, ($policy['sleepMilliseconds'])(2, $mk('')));
    }

    public function test_a_401_gets_one_fresh_token_and_a_retry(): void
    {
        $this->fakeApi([self::BASE.'/v1/product-state/*' => Http::sequence()->push([], 401)->push([['productName' => 'EGD', 'productCategory' => 'EmailProtection', 'productState' => 'Healthy']])]);

        $this->assertCount(1, app(BarracudaClient::class)->productState('1001'));
        $tokenCalls = collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'authorization/token'))->count();
        $this->assertSame(2, $tokenCalls);
    }

    public function test_transient_throttle_is_retried_then_succeeds(): void
    {
        Http::fake([
            '*/authorization/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*/accounts/*' => Http::sequence()->push(['code' => 'rate'], 429)->push(['code' => 'oops'], 503)->push(['accounts' => []], 200),
            '*' => Http::response(['accounts' => []], 200),
        ]);

        $this->assertIsArray(app(BarracudaClient::class)->childAccounts());
        Http::assertSentCount(4);   // token + 429 + 503 + 200
    }

    public function test_client_error_is_not_retried(): void
    {
        Http::fake([
            '*/authorization/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*' => Http::response(['code' => 'bad'], 400),
        ]);

        try {
            app(BarracudaClient::class)->childAccounts();
            $this->fail('A 400 should throw.');
        } catch (BarracudaException $e) {
            $this->assertSame('api_error', $e->reason);
        }
        Http::assertSentCount(2);   // token + one data call, no retries
    }
}
