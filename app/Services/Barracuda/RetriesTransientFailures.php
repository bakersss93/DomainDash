<?php

namespace App\Services\Barracuda;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Shared retry policy for the Barracuda HTTP clients: connection errors, 429 and 502/503/504 are retried twice with a
 * short back-off (a numeric Retry-After header is honoured, capped at 5 s). Anything else (400, 401, 403, 404, 500) is returned straight away so existing error mapping and the
 * 401 re-authentication keep working. After the last attempt the final response (or exception) is handed back unchanged.
 */
trait RetriesTransientFailures
{
    /** Longest Retry-After wait honoured inline; a client may override this. */
    protected function retryAfterCapMs(): int
    {
        return 5000;
    }

    /** @return array{times:int,sleepMilliseconds:\Closure,when:\Closure,throw:bool} */
    protected function retryPolicy(): array
    {
        return [
            'times' => 3,
            'sleepMilliseconds' => function (int $attempt, Throwable $e): int {
                $default = $attempt <= 1 ? 300 : 1200;
                $after = $e instanceof RequestException ? $e->response->header('Retry-After') : '';

                // Honour a numeric Retry-After (seconds), but never stall a queue worker for longer than retryAfterCapMs().
                return ctype_digit($after) ? min($this->retryAfterCapMs(), max($default, (int) $after * 1000)) : $default;
            },
            // $e is null for a response that is neither successful nor failed (e.g. a 3xx that is deliberately not followed).
            'when' => static fn (?Throwable $e): bool => $e instanceof ConnectionException
                || ($e instanceof RequestException && in_array($e->response->status(), [429, 502, 503, 504], true)),
            'throw' => false,
        ];
    }
}
