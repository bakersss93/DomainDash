<?php

namespace App\Services\Saml;

/** Entra group / tenant / object IDs: tolerant parsing of what people paste (spaces, braces, upper case). */
final class Guid
{
    public const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** Lower-case GUID without braces, quotes or whitespace; null when the value is not a GUID. */
    public static function normalise(string $value): ?string
    {
        $v = strtolower(preg_replace('/[\s{}"\'<>()]+/u', '', $value) ?? '');

        return preg_match(self::PATTERN, $v) ? $v : null;
    }
}
