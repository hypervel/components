<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Console;

use Hypervel\Ssh\Console\StreamRoundTrip;
use Hypervel\Ssh\Console\WorkloadPayload;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use Override;

use function min;
use function str_ends_with;
use function stream_wrapper_unregister;
use function strlen;
use function substr;

class StreamRoundTripTest extends TestCase
{
    protected const string STREAM_SCHEME = 'ssh-round-trip-test';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(stream_wrapper_register(self::STREAM_SCHEME, InterlockedEchoStream::class));
    }

    #[Override]
    protected function tearDown(): void
    {
        stream_wrapper_unregister(self::STREAM_SCHEME);

        parent::tearDown();
    }

    /**
     * Assert writes and reads advance together under backpressure.
     */
    public function testRoundTripsAnInterlockedStreamWithoutRetainingTheResponse(): void
    {
        $payload = new WorkloadPayload((WorkloadPayload::CHUNK_SIZE * 2) + 37);
        $stream = $this->openStream('echo');

        try {
            $this->assertSame($payload->size(), StreamRoundTrip::run($stream, $payload, 1));
        } finally {
            fclose($stream);
        }
    }

    /**
     * Assert a byte mismatch fails the workload verification.
     */
    public function testRejectsAMismatchedResponse(): void
    {
        $payload = new WorkloadPayload(WorkloadPayload::CHUNK_SIZE + 17);
        $stream = $this->openStream('corrupt');

        try {
            $this->expectException(SshException::class);
            $this->expectExceptionMessage('The SSH workload stream response did not match the sent payload.');

            StreamRoundTrip::run($stream, $payload, 1);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Assert inactivity timeouts must be positive.
     */
    public function testRejectsANonPositiveInactivityTimeout(): void
    {
        $stream = $this->openStream('echo');

        try {
            $this->expectException(InvalidArgumentException::class);

            StreamRoundTrip::run($stream, new WorkloadPayload(1), 0);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Open a controlled echo stream.
     *
     * @return resource
     */
    protected function openStream(string $mode): mixed
    {
        $stream = fopen(self::STREAM_SCHEME . "://{$mode}", 'r+');

        if ($stream === false) {
            $this->fail('Unable to open the controlled SSH round-trip stream.');
        }

        return $stream;
    }
}

class InterlockedEchoStream
{
    public mixed $context;

    protected string $pending = '';

    protected bool $corrupt = false;

    protected bool $corrupted = false;

    /**
     * Open the controlled stream.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->corrupt = str_ends_with($path, '//corrupt');

        return true;
    }

    /**
     * Accept one bounded write only after the prior echo has been read.
     */
    public function stream_write(string $bytes): int
    {
        if ($this->pending !== '') {
            return 0;
        }

        $written = min(1024, strlen($bytes));
        $this->pending = substr($bytes, 0, $written);

        return $written;
    }

    /**
     * Return pending echo bytes.
     */
    public function stream_read(int $length): string
    {
        $bytes = substr($this->pending, 0, $length);
        $this->pending = substr($this->pending, strlen($bytes));

        if ($this->corrupt && ! $this->corrupted && $bytes !== '') {
            $bytes[0] = $bytes[0] === 'x' ? 'y' : 'x';
            $this->corrupted = true;
        }

        return $bytes;
    }

    /**
     * Report that more payload may still arrive.
     */
    public function stream_eof(): bool
    {
        return false;
    }

    /**
     * Accept stream blocking-mode changes.
     */
    public function stream_set_option(int $option, int $argumentOne, ?int $argumentTwo): bool
    {
        return true;
    }

    /**
     * Return stream metadata.
     *
     * @return array<string, mixed>
     */
    public function stream_stat(): array
    {
        return [];
    }
}
