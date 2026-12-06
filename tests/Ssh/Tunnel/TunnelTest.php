<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Tunnel;

use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use RuntimeException;

use function rewind;
use function serialize;
use function stream_socket_server;

class TunnelTest extends TestCase
{
    /**
     * Assert tunnel reads and writes the stream.
     */
    public function testTunnelReadsAndWritesStream(): void
    {
        $stream = fopen('php://temp', 'r+');
        $tunnel = new Tunnel($stream, '127.0.0.1', 5432);

        $this->assertSame(5, $tunnel->write('hello'));
        rewind($stream);
        $this->assertSame('hello', $tunnel->read());
        $this->assertSame('127.0.0.1', $tunnel->host);
        $this->assertSame(5432, $tunnel->port);
    }

    /**
     * Assert tunnel close callbacks run once.
     */
    public function testTunnelCloseCallbacksRunOnce(): void
    {
        $closed = 0;
        $tunnel = new Tunnel(fopen('php://temp', 'r+'), '127.0.0.1', 5432, function () use (&$closed): void {
            ++$closed;
        });
        $tunnel->onClose(function () use (&$closed): void {
            ++$closed;
        });

        $tunnel->close();
        $tunnel->close();

        $this->assertSame(2, $closed);
    }

    /**
     * Assert one failing close callback does not prevent later cleanup.
     */
    public function testTunnelCloseRunsEveryCallbackAndPreservesTheFirstFailure(): void
    {
        $failure = new RuntimeException('first callback failed');
        $laterCallbackRan = false;
        $tunnel = new Tunnel(
            fopen('php://temp', 'r+'),
            '127.0.0.1',
            5432,
            fn () => throw $failure,
        );
        $tunnel->onClose(function () use (&$laterCallbackRan): void {
            $laterCallbackRan = true;
        });

        try {
            $tunnel->close();
            $this->fail('Expected tunnel cleanup to report the first callback failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($laterCallbackRan);

        $tunnel->close();
    }

    /**
     * Assert live tunnels cannot serialize.
     */
    public function testTunnelCannotSerialize(): void
    {
        $this->expectException(SshException::class);

        serialize(new Tunnel(fopen('php://temp', 'r+'), '127.0.0.1', 5432));
    }

    /**
     * Assert local forwards parse listen and remote endpoints.
     */
    public function testLocalForwardParsesEndpoints(): void
    {
        $manager = new TunnelTestManager;
        $forward = $manager->to('bastion.internal')
            ->forwardLocal('127.0.0.1:15432', '10.0.0.5:5432');

        $this->assertSame('127.0.0.1', $forward->listenHost);
        $this->assertSame(15432, $forward->listenPort);
        $this->assertSame('10.0.0.5', $forward->remoteHost);
        $this->assertSame(5432, $forward->remotePort);
    }

    /**
     * Assert a stopped local forward releases its assigned port.
     */
    public function testLocalForwardReleasesItsEphemeralListenPort(): void
    {
        $forward = (new TunnelTestManager)
            ->to('bastion.internal')
            ->forwardLocal('127.0.0.1:0', '10.0.0.5:5432')
            ->start();

        try {
            $address = $forward->address();
            $this->assertNotSame('127.0.0.1:0', $address);
            $this->assertSame(0, $forward->listenPort);
            $this->assertSame(5432, $forward->remotePort);
        } finally {
            $forward->stop();
        }

        $listener = stream_socket_server("tcp://{$address}");
        $this->assertIsResource($listener);
        fclose($listener);
    }

    /**
     * Assert local forwards parse bracketed IPv6 endpoints.
     */
    public function testLocalForwardParsesBracketedIpv6Endpoints(): void
    {
        $forward = (new TunnelTestManager)
            ->to('bastion.internal')
            ->forwardLocal('[::1]:15432', '[2001:db8::5]:5432');

        $this->assertSame('::1', $forward->listenHost);
        $this->assertSame('[::1]:15432', $forward->address());
        $this->assertSame(15432, $forward->listenPort);
        $this->assertSame('2001:db8::5', $forward->remoteHost);
        $this->assertSame(5432, $forward->remotePort);
    }

    /**
     * Assert local-forward remote ports cannot be ephemeral.
     */
    public function testLocalForwardRejectsEphemeralRemotePort(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new TunnelTestManager)
            ->to('bastion.internal')
            ->forwardLocal('127.0.0.1:0', 'node.internal:0');
    }
}

class TunnelTestManager extends SshManager
{
    public function __construct()
    {
    }

    /**
     * Get the default SSH port.
     */
    public function defaultPort(): int
    {
        return 22;
    }
}
