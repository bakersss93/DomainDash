<?php

namespace App\Services\Barracuda;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Shared retry policy for the Barracuda HTTP clients: connection errors, 429 and 502/503/504 are retried twice with a
 * short back-off. Anything else (400, 401, 403, 404, 500) is returned straight away so existing error mapping and the
 * 401 re-authentication keep working. After the last attempt the final response (or exception) is handed back unchanged.
 */
trait RetriesTransientFailures
{
    /** @return array{times:list<int>,when:\Closure,throw:bool} */
    protected function retryPolicy(): array
    {
        return [
            'times' => [300, 1200],
            'when' => static fn (Throwable $e): bool => $e instanceof ConnectionException
                || ($e instanceof RequestException && in_array($e->response->status(), [429, 502, 503, 504], true)),
            'throw' => false,
        ];
    }
}
