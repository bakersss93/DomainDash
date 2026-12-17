<?php

namespace App\Support\Security;

/** Shared "is this a public internet address" checks (SSRF guards for admin-configurable hosts). */
class PublicNetwork
{
    /** @return list<string> */
    public static function addressesFor(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = $v4;
        }
        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $r) {
                if (! empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }

        return $ips;
    }

    public static function isPublic(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 16) {
            // IPv6 forms that carry an IPv4 address are judged by that address, whichever way they are written:
            // ::ffff:a.b.c.d / ::ffff:7f00:1 (mapped), ::a.b.c.d (compatible), 64:ff9b::/96 (NAT64), 2002::/16 (6to4), ::ffff:0:a.b.c.d (SIIT).
            $zeros10 = substr($bin, 0, 10) === str_repeat("\0", 10);
            if ($zeros10 && substr($bin, 10, 2) === "\xff\xff") {
                return self::isPublic(inet_ntop(substr($bin, 12, 4)));
            }
            if (substr($bin, 0, 12) === str_repeat("\0", 12)) {
                return $bin === str_repeat("\0", 16) || $bin === str_repeat("\0", 15)."\1" ? false : self::isPublic(inet_ntop(substr($bin, 12, 4)));
            }
            if (substr($bin, 0, 12) === "\x00\x64\xff\x9b".str_repeat("\0", 8)) {
                return self::isPublic(inet_ntop(substr($bin, 12, 4)));
            }
            if (substr($bin, 0, 2) === "\x20\x02") {
                return self::isPublic(inet_ntop(substr($bin, 2, 4)));
            }
            if (substr($bin, 0, 8) === str_repeat("\0", 8) && substr($bin, 8, 4) === "\xff\xff\x00\x00") {
                return self::isPublic(inet_ntop(substr($bin, 12, 4)));
            }
            $first = ord($bin[0]);
            $second = ord($bin[1]);
            // multicast ff00::/8, link-local fe80::/10, deprecated site-local fec0::/10, unique-local fc00::/7 (PHP flags cover fc00::/7 too; kept explicit)
            if ($first === 0xff || ($first === 0xfe && ($second & 0xc0) >= 0x80) || ($first & 0xfe) === 0xfc) {
                return false;
            }
            // documentation 2001:db8::/32
            if (substr($bin, 0, 4) === "\x20\x01\x0d\xb8") {
                return false;
            }

            return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        // IPv4: private and reserved per PHP, plus the ranges its flags miss.
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        $long = ip2long($ip);
        foreach (['100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3'] as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $mask = -1 << (32 - (int) $bits);
            if (($long & $mask) === (ip2long($net) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
