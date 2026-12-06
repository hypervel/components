<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Support;

use Hypervel\Ssh\Support\EndpointParser;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class EndpointParserTest extends TestCase
{
    /**
     * Assert endpoint forms are parsed.
     *
     * @param array{0: string, 1: int} $expected
     */
    #[DataProvider('validEndpointProvider')]
    public function testEndpointsAreParsed(string $endpoint, ?int $defaultPort, array $expected): void
    {
        $this->assertSame($expected, EndpointParser::parse($endpoint, $defaultPort));
    }

    /**
     * Provide valid SSH endpoints.
     */
    public static function validEndpointProvider(): array
    {
        return [
            'hostname and port' => ['node.internal:2222', null, ['node.internal', 2222]],
            'IPv4 and port' => ['127.0.0.1:22', null, ['127.0.0.1', 22]],
            'bracketed IPv6 and port' => ['[2001:db8::5]:2200', null, ['2001:db8::5', 2200]],
            'plain hostname with default' => ['node.internal', 22, ['node.internal', 22]],
            'plain IPv4 with default' => ['127.0.0.1', 2222, ['127.0.0.1', 2222]],
        ];
    }

    /**
     * Assert ephemeral ports require explicit permission.
     */
    public function testEphemeralPortsRequireExplicitPermission(): void
    {
        $this->assertSame(
            ['127.0.0.1', 0],
            EndpointParser::parse('127.0.0.1:0', allowEphemeralPort: true),
        );

        $this->expectException(InvalidArgumentException::class);

        EndpointParser::parse('127.0.0.1:0');
    }

    /**
     * Assert malformed endpoints are rejected.
     */
    #[DataProvider('invalidEndpointProvider')]
    public function testMalformedEndpointsAreRejected(string $endpoint, ?int $defaultPort = null): void
    {
        $this->expectException(InvalidArgumentException::class);

        EndpointParser::parse($endpoint, $defaultPort);
    }

    /**
     * Provide malformed SSH endpoints.
     */
    public static function invalidEndpointProvider(): array
    {
        return [
            'missing port without default' => ['node.internal'],
            'empty host' => [':22'],
            'empty port' => ['node.internal:'],
            'non-decimal port' => ['node.internal:ssh'],
            'port above maximum' => ['node.internal:65536'],
            'unbracketed IPv6' => ['2001:db8::5:22'],
            'unbracketed IPv6 with default' => ['2001:db8::5', 22],
            'bracketed hostname' => ['[node.internal]:22'],
            'bracketed IPv6 without port' => ['[2001:db8::5]', 22],
            'unterminated IPv6' => ['[2001:db8::5:22'],
            'trailing data' => ['[2001:db8::5]:22/path'],
            'control character' => ["node\n.internal:22"],
            'invalid default port' => ['node.internal', 0],
        ];
    }

    /**
     * Assert endpoints are formatted canonically.
     */
    #[DataProvider('canonicalEndpointProvider')]
    public function testEndpointsAreFormattedCanonically(string $host, int $port, string $expected): void
    {
        $this->assertSame($expected, EndpointParser::format($host, $port));
    }

    /**
     * Provide canonical SSH endpoint forms.
     */
    public static function canonicalEndpointProvider(): array
    {
        return [
            'hostname' => ['node.internal', 22, 'node.internal:22'],
            'IPv4' => ['127.0.0.1', 2222, '127.0.0.1:2222'],
            'IPv6' => ['2001:db8::5', 2200, '[2001:db8::5]:2200'],
        ];
    }
}
