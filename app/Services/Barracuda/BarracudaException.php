<?php

namespace App\Services\Barracuda;

use RuntimeException;

/** A Barracuda API / token failure with an operator-safe message (never contains a secret or a token). */
class BarracudaException extends RuntimeException
{
    public const HELP = 'integrations/barracuda-connection';

    public function __construct(string $message, public readonly string $reason, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
