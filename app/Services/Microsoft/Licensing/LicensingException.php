<?php

namespace App\Services\Microsoft\Licensing;

use RuntimeException;

/**
 * A licensing token / Graph failure with an operator-safe message (never contains a token, secret or raw Microsoft body).
 *
 * reason: consent_required | no_gdap_role | mfa_required | reauthorise_required | throttled | not_authorised |
 *         unsafe_next_link | unreachable | graph_error | bad_response | invalid_tenant
 */
class LicensingException extends RuntimeException
{
    public const HELP = 'integrations/microsoft-365-licensing';

    public function __construct(string $message, public readonly string $reason, public readonly ?int $status = null, public readonly ?int $retryAfter = null, public readonly ?string $aadsts = null)
    {
        parent::__construct($message);
    }
}
