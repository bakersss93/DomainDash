<?php

namespace App\Services\Saml;

use RuntimeException;

/** A sign-in refusal. getMessage() is safe to show the user; $reason is for the audit log only. */
class SamlException extends RuntimeException
{
    /** Claim summary (SamlDiagnostics::claimsFrom) once the assertion was verified; null when refused earlier. */
    public ?array $claims = null;

    public function __construct(string $publicMessage, public readonly string $reason = 'denied', public readonly array $context = [])
    {
        parent::__construct($publicMessage);
    }
}
