<?php

namespace Tests\Unit;

use App\Support\Security\PublicNetwork;
use PHPUnit\Framework\TestCase;

class PublicNetworkTest extends TestCase
{
    /** @dataProvider blocked */
    public function test_private_loopback_and_embedded_private_addresses_are_not_public(string $ip): void
    {
        $this->assertFalse(PublicNetwork::isPublic($ip), $ip);
    }

    /** @dataProvider allowed */
    public function test_ordinary_public_addresses_are_public(string $ip): void
    {
        $this->assertTrue(PublicNetwork::isPublic($ip), $ip);
    }

    public static function blocked(): array
    {
        return array_map(fn ($i) => [$i], [
            '127.0.0.1', '10.1.2.3', '169.254.169.254', '100.64.0.1', '192.0.0.1', '198.18.0.1', '192.0.2.1', '224.0.0.1', '::1', '::', 'fe80::1', 'fec0::1', 'ff02::1', 'fd00::1',
            '::ffff:127.0.0.1', '::ffff:7f00:1', '0:0:0:0:0:ffff:127.0.0.1', '::127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::', '2002:a00:1::', '::ffff:0:7f00:1', '::ffff:a9fe:a9fe', 'not an ip',
        ]);
    }

    public static function allowed(): array
    {
        return array_map(fn ($i) => [$i], ['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111', '::ffff:8.8.8.8', '64:ff9b::808:808', '2002:808:808::']);
    }
}
