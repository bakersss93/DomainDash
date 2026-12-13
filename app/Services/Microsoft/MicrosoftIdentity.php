<?php

namespace App\Services\Microsoft;

/** Claims from a fully validated Entra ID token. Only fields the matcher may rely on are exposed. */
final class MicrosoftIdentity
{
    public function mfaClaimed(): bool
    {
        return in_array('mfa', $this->amr, true);
    }

    public function __construct(
        public readonly string $tenantId,
        public readonly string $objectId,
        /** preferred_username (UPN): its domain is verified in the tenant. */
        public readonly ?string $upn,
        /** The mutable `email` claim: only usable when emailDomainOwnerVerified is true. */
        public readonly ?string $email,
        public readonly bool $emailDomainOwnerVerified,
        public readonly ?string $name,
        /** @var list<string> `amr` claim values (empty when the token carries none). */
        public readonly array $amr = [],
        /** Unix time Microsoft authenticated the person (`auth_time`), null when the token did not say. */
        public readonly ?int $authTime = null,
    ) {
    }
}
