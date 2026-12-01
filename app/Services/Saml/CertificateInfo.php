<?php

namespace App\Services\Saml;

use Illuminate\Support\Carbon;

/**
 * Human-readable facts about an X.509 certificate, always parsed from the certificate bytes
 * (openssl_x509_parse / openssl_x509_fingerprint); a file name or label is never trusted.
 */
class CertificateInfo
{
    /** Warn when the certificate has fewer than this many days left. */
    public const WARN_DAYS = 60;

    /**
     * @param  string  $cert  bare base64 body or a PEM block
     * @return array{subject:string,issuer:string,serial:string,algorithm:string,valid_from:Carbon,valid_to:Carbon,days_left:int,expired:bool,expiring:bool,sha1:string,sha256:string}|null
     */
    public static function describe(?string $cert): ?array
    {
        $b64 = preg_replace('/\s+/', '', (string) preg_replace('/-----(BEGIN|END) CERTIFICATE-----/', '', (string) $cert));
        if ($b64 === '' || strlen($b64) > 20000) {
            return null;
        }

        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($b64, 64, "\n")."-----END CERTIFICATE-----\n";
        $p = @openssl_x509_parse($pem);
        if (! is_array($p)) {
            return null;
        }

        $to = Carbon::createFromTimestamp($p['validTo_time_t']);
        $daysLeft = (int) floor(now()->diffInDays($to, false));

        return [
            'subject' => self::dn((array) ($p['subject'] ?? [])),
            'issuer' => self::dn((array) ($p['issuer'] ?? [])),
            'serial' => self::colonHex((string) ($p['serialNumberHex'] ?? '')),
            'algorithm' => (string) ($p['signatureTypeSN'] ?? $p['signatureTypeLN'] ?? 'unknown'),
            'valid_from' => Carbon::createFromTimestamp($p['validFrom_time_t']),
            'valid_to' => $to,
            'days_left' => $daysLeft,
            'expired' => $to->isPast(),
            'expiring' => ! $to->isPast() && $daysLeft < self::WARN_DAYS,
            'sha1' => self::colonHex((string) @openssl_x509_fingerprint($pem, 'sha1')),
            'sha256' => self::colonHex((string) @openssl_x509_fingerprint($pem, 'sha256')),
        ];
    }

    private static function dn(array $parts): string
    {
        if (isset($parts['CN'])) {
            return implode(', ', (array) $parts['CN']).(count($parts) > 1 ? ' ('.implode(', ', array_map(fn ($k, $v) => $k.'='.implode('/', (array) $v), array_keys(array_diff_key($parts, ['CN' => 1])), array_diff_key($parts, ['CN' => 1]))).')' : '');
        }

        return implode(', ', array_map(fn ($k, $v) => $k.'='.implode('/', (array) $v), array_keys($parts), $parts)) ?: 'unknown';
    }

    private static function colonHex(string $hex): string
    {
        $hex = strtoupper(preg_replace('/[^0-9a-fA-F]/', '', $hex));

        return $hex === '' ? '' : implode(':', str_split($hex, 2));
    }
}
