<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Support\IpAddress;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class SupportIpAddressTest extends TestCase
{
    public function testNetwork(): void
    {
        $this->assertSame('203.0.113.10', IpAddress::network('203.0.113.10'));
        $this->assertSame('2001:db8:1:2::/64', IpAddress::network('2001:db8:1:2:aaaa::b'));
        $this->assertSame('2001:db8:1:2::/64', IpAddress::network('2001:DB8:1:2::1'));
        $this->assertSame('2001:db8:1:3::/64', IpAddress::network('2001:db8:1:3::b'));
        $this->assertSame('203.0.113.10', IpAddress::network('::ffff:203.0.113.10'));
        $this->assertSame('203.0.113.10', IpAddress::network('::ffff:cb00:710a'));
        $this->assertSame('unknown', IpAddress::network('unknown'));
        $this->assertSame('', IpAddress::network(''));
    }

    public function testNetworkWithPrefixLength(): void
    {
        $this->assertSame('::/0', IpAddress::network('2001:db8:1:2:aaaa::b', 0));
        $this->assertSame('2001:db8:1:200::/56', IpAddress::network('2001:db8:1:2ff:aaaa::b', 56));
        $this->assertSame('2001:db8:1::/48', IpAddress::network('2001:db8:1:2:aaaa::b', 48));
        $this->assertSame('2001:db8:1:20::/60', IpAddress::network('2001:db8:1:2f:aaaa::b', 60));
        $this->assertSame('2001:db8:1:2:aaaa::b', IpAddress::network('2001:db8:1:2:aaaa::b', 128));
        $this->assertSame('203.0.113.10', IpAddress::network('::ffff:203.0.113.10', 128));
        $this->assertSame('203.0.113.10', IpAddress::network('203.0.113.10', 56));
    }

    public function testNetworkWithDefaultPrefixLength(): void
    {
        IpAddress::useIpv6PrefixLength(56);

        $this->assertSame('2001:db8:1:200::/56', IpAddress::network('2001:db8:1:2ff:aaaa::b'));
        $this->assertSame('2001:db8:1:2::/64', IpAddress::network('2001:db8:1:2:aaaa::b', 64));

        IpAddress::flushState();

        $this->assertSame('2001:db8:1:2ff::/64', IpAddress::network('2001:db8:1:2ff:aaaa::b'));
    }

    #[DataProvider('invalidIpv6PrefixLengths')]
    public function testNetworkRejectsInvalidIpv6PrefixLength(int $length): void
    {
        $this->expectException(InvalidArgumentException::class);

        IpAddress::network('2001:db8:1:2:aaaa::b', $length);
    }

    #[DataProvider('invalidIpv6PrefixLengths')]
    public function testUseIpv6PrefixLengthRejectsInvalidLength(int $length): void
    {
        $this->expectException(InvalidArgumentException::class);

        IpAddress::useIpv6PrefixLength($length);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function invalidIpv6PrefixLengths(): array
    {
        return [
            'negative' => [-1],
            'negative byte boundary' => [-8],
            'above maximum' => [129],
        ];
    }
}
