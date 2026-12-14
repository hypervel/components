<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Terminal;

use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Exceptions\TimeoutException;
use Hypervel\Ssh\Terminal\Terminal;
use Hypervel\Tests\TestCase;
use RuntimeException;

use function fwrite;
use function rewind;
use function serialize;
use function stream_wrapper_unregister;

class TerminalTest extends TestCase
{
    protected const STREAM_SCHEME = 'hypervel-terminal-test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(stream_wrapper_register(self::STREAM_SCHEME, TerminalReadFailureStreamWrapper::class));
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(self::STREAM_SCHEME);

        parent::tearDown();
    }

    /**
     * Assert terminal reads and writes the stream.
     */
    public function testTerminalReadsAndWritesStream(): void
    {
        $stream = fopen('php://temp', 'r+');
        $terminal = new Terminal($stream);

        $this->assertSame(5, $terminal->write('hello'));
        rewind($stream);
        $this->assertSame('hello', $terminal->read());
    }

    /**
     * Assert terminal EOF and exit status are exposed.
     */
    public function testTerminalExposesEofAndExitStatus(): void
    {
        $stream = fopen('php://temp', 'r+');
        $terminal = new Terminal($stream);

        fwrite($stream, 'ok');
        rewind($stream);

        $this->assertFalse($terminal->eof());
        $this->assertSame('ok', $terminal->read(2));
        $this->assertSame('', $terminal->read(2));
        $this->assertTrue($terminal->eof());
        $this->assertNull($terminal->exitStatus());
    }

    /**
     * Assert terminal read timeouts use the stream timeout metadata.
     */
    public function testTerminalReportsReadTimeout(): void
    {
        $terminal = new TerminalMetadataHarness(
            fopen(self::STREAM_SCHEME . '://timeout', 'r'),
            ['timed_out' => true],
        );

        $this->expectException(TimeoutException::class);
        $this->expectExceptionMessage('The SSH terminal read timed out without output.');

        $terminal->read();
    }

    /**
     * Assert terminal read failures without timeout metadata remain SSH errors.
     */
    public function testTerminalReportsOrdinaryReadFailure(): void
    {
        $terminal = new TerminalMetadataHarness(
            fopen(self::STREAM_SCHEME . '://failure', 'r'),
            ['timed_out' => false],
        );

        $this->expectException(SshException::class);
        $this->expectExceptionMessage('Unable to read from the SSH terminal.');

        $terminal->read();
    }

    /**
     * Assert terminal close callbacks run once.
     */
    public function testTerminalCloseCallbackRunsOnce(): void
    {
        $closed = 0;
        $terminal = new Terminal(fopen('php://temp', 'r+'), function () use (&$closed): void {
            ++$closed;
        });
        $terminal->onClose(function () use (&$closed): void {
            ++$closed;
        });

        $terminal->close();
        $terminal->close();

        $this->assertSame(2, $closed);
    }

    /**
     * Assert one failing close callback does not prevent later cleanup.
     */
    public function testTerminalCloseRunsEveryCallbackAndPreservesTheFirstFailure(): void
    {
        $failure = new RuntimeException('first callback failed');
        $laterCallbackRan = false;
        $terminal = new Terminal(
            fopen('php://temp', 'r+'),
            fn () => throw $failure,
        );
        $terminal->onClose(function () use (&$laterCallbackRan): void {
            $laterCallbackRan = true;
        });

        try {
            $terminal->close();
            $this->fail('Expected terminal cleanup to report the first callback failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue($laterCallbackRan);
        $this->assertTrue($terminal->eof());

        $terminal->close();
    }

    /**
     * Assert live terminals cannot serialize.
     */
    public function testTerminalCannotSerialize(): void
    {
        $this->expectException(SshException::class);

        serialize(new Terminal(fopen('php://temp', 'r+')));
    }
}

class TerminalMetadataHarness extends Terminal
{
    /**
     * @param resource $stream
     * @param array<string, mixed> $streamMetadata
     */
    public function __construct(mixed $stream, protected array $streamMetadata)
    {
        parent::__construct($stream);
    }

    /**
     * Get controlled stream metadata.
     *
     * @return array<string, mixed>
     */
    protected function metadata(): array
    {
        return $this->streamMetadata;
    }
}

class TerminalReadFailureStreamWrapper
{
    public mixed $context;

    /**
     * Open the fake terminal stream.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /**
     * Return a terminal read failure.
     */
    public function stream_read(int $count): false
    {
        return false;
    }

    /**
     * Determine if the fake terminal reached EOF.
     */
    public function stream_eof(): bool
    {
        return false;
    }
}
