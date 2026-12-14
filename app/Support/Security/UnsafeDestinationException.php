<?php

namespace App\Support\Security;

use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Message\RequestInterface;

/** A request was refused because its host is not a public internet address. Never retried. */
class UnsafeDestinationException extends ConnectException
{
    public function __construct(string $host, string $why, RequestInterface $request)
    {
        parent::__construct("Refused to connect to {$host}: {$why}.", $request);
    }
}
