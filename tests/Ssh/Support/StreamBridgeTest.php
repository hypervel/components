<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Support;

use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Support\StreamBridge;
use Hypervel\Tests\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function feof;
use function fread;
use function fwrite;
use function Hypervel\Coroutine\parallel;
use function is_resource;
use function is_string;
use function microtime;
use function min;
use function realpath;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function stream_socket_shutdown;
use function stream_wrapper_unregister;
use function strlen;
use function substr;
use function usleep;

class StreamBridgeTest extends TestCase
{
    protected const WRITE_CHUNK_BYTES = 8192;

    protected const WRITE_SCHEME = 'sshbridgewrite';

    /**
     * Assert a false SSH write is reported immediately.
     */
    public function testRemoteWriteFailureThrowsImmediately(): void
    {
        $stream = $this->writeStream(false, false);
        $pending = 'payload';

        try {
            $this->expectException(SshException::class);
            $this->expectExceptionMessage('write failed');

            StreamBridgeTestHarness::flushRemote($stream, $pending);
        } finally {
            fclose($stream);
            stream_wrapper_unregister(self::WRITE_SCHEME);
        }
    }

    /**
     * Assert zero remains SSH write backpressure even after read EOF.
     */
    public function testRemoteZeroWriteRemainsBackpressureAfterReadEof(): void
    {
        $stream = $this->writeStream(0, true);
        $pending = 'payload';

        try {
            $this->assertFalse(StreamBridgeTestHarness::flushRemote($stream, $pending));
            $this->assertSame('payload', $pending);
        } finally {
            fclose($stream);
            stream_wrapper_unregister(self::WRITE_SCHEME);
        }
    }

    /**
     * Assert a false local write is reported immediately.
     */
    public function testLocalWriteFailureThrowsImmediately(): void
    {
        $stream = $this->writeStream(false, false);
        $pending = 'payload';

        try {
            $this->expectException(SshException::class);
            $this->expectExceptionMessage('write failed');

            StreamBridgeTestHarness::flushLocal($stream, $pending);
        } finally {
            fclose($stream);
            stream_wrapper_unregister(self::WRITE_SCHEME);
        }
    }

    /**
     * Assert local backpressure remains retryable after read EOF.
     */
    public function testLocalZeroWriteRemainsBackpressureAfterReadEof(): void
    {
        $stream = $this->writeStream(0, true);
        $pending = 'payload';

        try {
            $this->assertFalse(StreamBridgeTestHarness::flushLocal($stream, $pending));
            $this->assertSame('payload', $pending);

            StreamBridgeWriteWrapper::$writeResult = strlen($pending);

            $this->assertTrue(StreamBridgeTestHarness::flushLocal($stream, $pending));
            $this->assertSame('', $pending);
        } finally {
            fclose($stream);
            stream_wrapper_unregister(self::WRITE_SCHEME);
        }
    }

    /**
     * Assert the bridge preserves simultaneous bidirectional stream data.
     */
    public function testBridgeTransfersBidirectionalDataWithBackpressure(): void
    {
        $leftPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $rightPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($leftPair === false || $rightPair === false) {
            $this->markTestSkipped('stream_socket_pair is not available on this platform.');
        }

        [$leftClient, $bridgeLeft] = $leftPair;
        [$bridgeRight, $rightClient] = $rightPair;
        $leftPayload = str_repeat('left-to-right:', 32768);
        $rightPayload = str_repeat('right-to-left:', 32768);

        try {
            [, $leftReceived, $rightReceived] = parallel([
                function () use ($bridgeLeft, $bridgeRight): string {
                    StreamBridge::bridge(
                        local: $bridgeLeft,
                        remote: $bridgeRight,
                        readFailureMessage: 'read failed',
                        writeFailureMessage: 'write failed',
                        remoteEofFailureMessage: 'eof failed',
                        sendRemoteEof: fn (): bool => $this->sendStreamEof($bridgeRight),
                    );

                    return 'bridged';
                },
                fn (): string => $this->exchange($leftClient, $leftPayload, strlen($rightPayload)),
                fn (): string => $this->exchange($rightClient, $rightPayload, strlen($leftPayload)),
            ]);
        } finally {
            foreach ([$leftClient, $bridgeLeft, $bridgeRight, $rightClient] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        $this->assertSame($rightPayload, $leftReceived);
        $this->assertSame($leftPayload, $rightReceived);
    }

    /**
     * Assert one side can finish writing and still receive the peer response.
     */
    public function testBridgePreservesDataAfterOneSideHalfCloses(): void
    {
        $leftPair = $this->tcpPair();
        $rightPair = $this->tcpPair();

        [$leftClient, $bridgeLeft] = $leftPair;
        [$bridgeRight, $rightClient] = $rightPair;
        $request = str_repeat('request:', 4096);
        $response = str_repeat('response:', 4096);
        $remoteEofCalls = 0;

        try {
            [, $leftReceived, $rightReceived] = parallel([
                function () use ($bridgeLeft, $bridgeRight, &$remoteEofCalls): string {
                    StreamBridge::bridge(
                        local: $bridgeLeft,
                        remote: $bridgeRight,
                        readFailureMessage: 'read failed',
                        writeFailureMessage: 'write failed',
                        remoteEofFailureMessage: 'eof failed',
                        sendRemoteEof: function () use ($bridgeRight, &$remoteEofCalls): bool {
                            ++$remoteEofCalls;

                            return $this->sendStreamEof($bridgeRight);
                        },
                    );

                    return 'bridged';
                },
                function () use ($leftClient, $request, $response): string {
                    try {
                        $this->writeAll($leftClient, $request);
                        stream_socket_shutdown($leftClient, STREAM_SHUT_WR);

                        $incoming = $this->readExactly($leftClient, strlen($response));
                        $this->waitForEof($leftClient);

                        return $incoming;
                    } finally {
                        if (is_resource($leftClient)) {
                            fclose($leftClient);
                        }
                    }
                },
                function () use ($rightClient, $request, $response): string {
                    try {
                        $incoming = $this->readExactly($rightClient, strlen($request));
                        $this->waitForEof($rightClient);
                        $this->writeAll($rightClient, $response);

                        return $incoming;
                    } finally {
                        if (is_resource($rightClient)) {
                            fclose($rightClient);
                        }
                    }
                },
            ]);
        } finally {
            foreach ([$leftClient, $bridgeLeft, $bridgeRight, $rightClient] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        $this->assertSame($response, $leftReceived);
        $this->assertSame($request, $rightReceived);
        $this->assertSame(1, $remoteEofCalls);
    }

    /**
     * Assert the remote side can finish writing while it continues receiving.
     *
     * This also pins the hooked runtime's false local-shutdown result: the peer
     * observes EOF and the bridge must continue without treating it as failure.
     */
    public function testBridgePropagatesRemoteHalfCloseWithoutClosingLocalInput(): void
    {
        $leftPair = $this->tcpPair();
        $rightPair = $this->tcpPair();

        [$leftClient, $bridgeLeft] = $leftPair;
        [$bridgeRight, $rightClient] = $rightPair;
        $request = str_repeat('request:', 4096);
        $response = str_repeat('response:', 4096);

        try {
            [, $leftReceived, $rightReceived] = parallel([
                function () use ($bridgeLeft, $bridgeRight): string {
                    StreamBridge::bridge(
                        local: $bridgeLeft,
                        remote: $bridgeRight,
                        readFailureMessage: 'read failed',
                        writeFailureMessage: 'write failed',
                        remoteEofFailureMessage: 'eof failed',
                        sendRemoteEof: fn (): bool => $this->sendStreamEof($bridgeRight),
                    );

                    return 'bridged';
                },
                function () use ($leftClient, $request, $response): string {
                    try {
                        $incoming = $this->readExactly($leftClient, strlen($response));
                        $this->waitForEof($leftClient);
                        $this->writeAll($leftClient, $request);
                        stream_socket_shutdown($leftClient, STREAM_SHUT_WR);

                        return $incoming;
                    } finally {
                        if (is_resource($leftClient)) {
                            fclose($leftClient);
                        }
                    }
                },
                function () use ($rightClient, $request, $response): string {
                    try {
                        $this->writeAll($rightClient, $response);
                        stream_socket_shutdown($rightClient, STREAM_SHUT_WR);

                        $incoming = $this->readExactly($rightClient, strlen($request));
                        $this->waitForEof($rightClient);

                        return $incoming;
                    } finally {
                        if (is_resource($rightClient)) {
                            fclose($rightClient);
                        }
                    }
                },
            ]);
        } finally {
            foreach ([$leftClient, $bridgeLeft, $bridgeRight, $rightClient] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        $this->assertSame($response, $leftReceived);
        $this->assertSame($request, $rightReceived);
    }

    /**
     * Assert simultaneous half-closes after large payloads preserve both payloads and EOFs.
     */
    public function testBridgePropagatesSimultaneousHalfClosesExactlyOnce(): void
    {
        $leftPair = $this->tcpPair();
        $rightPair = $this->tcpPair();

        [$leftClient, $bridgeLeft] = $leftPair;
        [$bridgeRight, $rightClient] = $rightPair;
        $leftPayload = str_repeat('left-to-right:', 65536);
        $rightPayload = str_repeat('right-to-left:', 65536);
        $remoteEofCalls = 0;

        try {
            [, $leftReceived, $rightReceived] = parallel([
                function () use ($bridgeLeft, $bridgeRight, &$remoteEofCalls): string {
                    StreamBridge::bridge(
                        local: $bridgeLeft,
                        remote: $bridgeRight,
                        readFailureMessage: 'read failed',
                        writeFailureMessage: 'write failed',
                        remoteEofFailureMessage: 'eof failed',
                        sendRemoteEof: function () use ($bridgeRight, &$remoteEofCalls): bool {
                            ++$remoteEofCalls;

                            return $this->sendStreamEof($bridgeRight);
                        },
                    );

                    return 'bridged';
                },
                function () use ($leftClient, $leftPayload, $rightPayload): string {
                    try {
                        return $this->exchangeAndHalfClose($leftClient, $leftPayload, strlen($rightPayload));
                    } finally {
                        if (is_resource($leftClient)) {
                            fclose($leftClient);
                        }
                    }
                },
                function () use ($rightClient, $leftPayload, $rightPayload): string {
                    try {
                        return $this->exchangeAndHalfClose($rightClient, $rightPayload, strlen($leftPayload));
                    } finally {
                        if (is_resource($rightClient)) {
                            fclose($rightClient);
                        }
                    }
                },
            ]);
        } finally {
            foreach ([$leftClient, $bridgeLeft, $bridgeRight, $rightClient] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        $this->assertSame($rightPayload, $leftReceived);
        $this->assertSame($leftPayload, $rightReceived);
        $this->assertSame(1, $remoteEofCalls);
    }

    /**
     * Assert a remote EOF signaling failure is reported distinctly.
     */
    public function testBridgeReportsRemoteEofSignalingFailure(): void
    {
        $leftPair = $this->tcpPair();
        $rightPair = $this->tcpPair();

        [$leftClient, $bridgeLeft] = $leftPair;
        [$bridgeRight, $rightClient] = $rightPair;
        stream_socket_shutdown($leftClient, STREAM_SHUT_WR);

        try {
            $this->expectException(SshException::class);
            $this->expectExceptionMessage('eof failed');

            StreamBridge::bridge(
                local: $bridgeLeft,
                remote: $bridgeRight,
                readFailureMessage: 'read failed',
                writeFailureMessage: 'write failed',
                remoteEofFailureMessage: 'eof failed',
                sendRemoteEof: fn (): bool => false,
            );
        } finally {
            foreach ([$leftClient, $bridgeLeft, $bridgeRight, $rightClient] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }
    }

    /**
     * Assert forced teardown does not begin graceful EOF signaling.
     */
    public function testBridgeForcedTeardownDoesNotSignalRemoteEof(): void
    {
        $leftPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $rightPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($leftPair === false || $rightPair === false) {
            $this->markTestSkipped('stream_socket_pair is not available on this platform.');
        }

        [$leftClient, $bridgeLeft] = $leftPair;
        [$bridgeRight, $rightClient] = $rightPair;
        $remoteEofCalls = 0;

        try {
            StreamBridge::bridge(
                local: $bridgeLeft,
                remote: $bridgeRight,
                readFailureMessage: 'read failed',
                writeFailureMessage: 'write failed',
                remoteEofFailureMessage: 'eof failed',
                sendRemoteEof: function () use (&$remoteEofCalls): bool {
                    ++$remoteEofCalls;

                    return true;
                },
                shouldContinue: fn (): bool => false,
            );
        } finally {
            foreach ([$leftClient, $bridgeLeft, $bridgeRight, $rightClient] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        $this->assertSame(0, $remoteEofCalls);
    }

    /**
     * Assert SSH source code does not select on SSH2 channel stream file descriptors.
     */
    public function testSshSourceDoesNotUseStreamSelect(): void
    {
        $sourceDirectory = realpath(__DIR__ . '/../../../src/ssh/src');

        $this->assertIsString($sourceDirectory);

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDirectory));

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = file_get_contents($file->getPathname());

            $this->assertIsString($contents);
            $this->assertStringNotContainsString('stream_select(', $contents, $file->getPathname());
        }
    }

    /**
     * Open a deterministic SSH-target write stream.
     *
     * @return resource
     */
    protected function writeStream(int|false $writeResult, bool $eof): mixed
    {
        StreamBridgeWriteWrapper::$writeResult = $writeResult;
        StreamBridgeWriteWrapper::$eof = $eof;

        $this->assertTrue(stream_wrapper_register(self::WRITE_SCHEME, StreamBridgeWriteWrapper::class));

        $stream = fopen(self::WRITE_SCHEME . '://target', 'w+');

        $this->assertIsResource($stream);

        return $stream;
    }

    /**
     * Open both ends of a loopback TCP connection.
     *
     * @return array{0: resource, 1: resource}
     */
    protected function tcpPair(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

        if (! is_resource($server)) {
            $this->fail("Unable to open test listener: {$errorMessage} ({$errorCode}).");
        }

        $address = stream_socket_get_name($server, false);

        if (! is_string($address)) {
            fclose($server);
            $this->fail('Unable to resolve test listener address.');
        }

        $client = stream_socket_client("tcp://{$address}", $errorCode, $errorMessage, 1);

        if (! is_resource($client)) {
            fclose($server);
            $this->fail("Unable to connect to test listener: {$errorMessage} ({$errorCode}).");
        }

        $accepted = stream_socket_accept($server, 1);
        fclose($server);

        if (! is_resource($accepted)) {
            fclose($client);
            $this->fail('Unable to accept test connection.');
        }

        return [$client, $accepted];
    }

    /**
     * Signal EOF to a test peer.
     *
     * @param resource $stream
     */
    protected function sendStreamEof(mixed $stream): bool
    {
        stream_socket_shutdown($stream, STREAM_SHUT_WR);

        return true;
    }

    /**
     * Exchange payloads with one side of the bridge.
     *
     * @param resource $stream
     */
    protected function exchange(mixed $stream, string $outgoing, int $expectedBytes): string
    {
        stream_set_blocking($stream, false);

        $incoming = '';
        $pending = $outgoing;
        $deadline = microtime(true) + 5;

        while ($pending !== '' || strlen($incoming) < $expectedBytes) {
            $progressed = false;

            if ($pending !== '') {
                $chunk = strlen($pending) > self::WRITE_CHUNK_BYTES
                    ? substr($pending, 0, self::WRITE_CHUNK_BYTES)
                    : $pending;

                $written = @fwrite($stream, $chunk);

                if (($written === false || $written === 0) && feof($stream)) {
                    $this->fail('Unable to write test stream payload.');
                }

                if ($written > 0) {
                    $pending = substr($pending, $written);
                    $progressed = true;
                }
            }

            $chunk = strlen($incoming) < $expectedBytes
                ? fread($stream, min(8192, $expectedBytes - strlen($incoming)))
                : '';

            if ($chunk === false) {
                $this->fail('Unable to read test stream payload.');
            }

            if ($chunk !== '') {
                $incoming .= $chunk;
                $progressed = true;
                if (strlen($incoming) > $expectedBytes) {
                    $this->fail('The bridge received more bytes than expected.');
                }
            } elseif (feof($stream) && strlen($incoming) < $expectedBytes) {
                $this->fail('The bridge closed before all expected bytes were received.');
            }

            if (microtime(true) >= $deadline) {
                $this->fail('Timed out waiting for bridged stream data.');
            }

            if (! $progressed) {
                usleep(200);
            }
        }

        fclose($stream);

        return $incoming;
    }

    /**
     * Send a payload and half-close while receiving the peer's payload and EOF.
     *
     * The stream is read while it is written. Writing everything first only works
     * where the kernel buffers a payload that nobody is reading yet, and how much
     * it buffers differs between kernel versions.
     *
     * @param resource $stream
     */
    protected function exchangeAndHalfClose(mixed $stream, string $outgoing, int $incomingBytes): string
    {
        [, $incoming] = parallel([
            function () use ($stream, $outgoing): void {
                $this->writeAll($stream, $outgoing);
                stream_socket_shutdown($stream, STREAM_SHUT_WR);
            },
            fn (): string => $this->readExactly($stream, $incomingBytes),
        ]);

        $this->waitForEof($stream);

        return $incoming;
    }

    /**
     * Write a full payload to a nonblocking stream.
     *
     * @param resource $stream
     */
    protected function writeAll(mixed $stream, string $payload): void
    {
        stream_set_blocking($stream, false);

        $pending = $payload;
        $deadline = microtime(true) + 5;

        while ($pending !== '') {
            $chunk = strlen($pending) > self::WRITE_CHUNK_BYTES
                ? substr($pending, 0, self::WRITE_CHUNK_BYTES)
                : $pending;

            $written = @fwrite($stream, $chunk);

            if (($written === false || $written === 0) && feof($stream)) {
                $this->fail('Unable to write test stream payload.');
            }

            if ($written > 0) {
                $pending = substr($pending, $written);
            } else {
                usleep(200);
            }

            if (microtime(true) >= $deadline) {
                $this->fail('Timed out writing test stream payload.');
            }
        }
    }

    /**
     * Read the expected number of bytes from a nonblocking stream.
     *
     * @param resource $stream
     */
    protected function readExactly(mixed $stream, int $expectedBytes): string
    {
        stream_set_blocking($stream, false);

        $incoming = '';
        $deadline = microtime(true) + 5;

        while (strlen($incoming) < $expectedBytes) {
            $chunk = fread($stream, min(8192, $expectedBytes - strlen($incoming)));

            if ($chunk === false) {
                $this->fail('Unable to read test stream payload.');
            }

            if ($chunk !== '') {
                $incoming .= $chunk;
            } elseif (feof($stream)) {
                $this->fail('The stream closed before all expected bytes were received.');
            } else {
                usleep(200);
            }

            if (microtime(true) >= $deadline) {
                $this->fail('Timed out reading test stream payload.');
            }
        }

        return $incoming;
    }

    /**
     * Wait for a stream to reach EOF without accepting additional data.
     *
     * @param resource $stream
     */
    protected function waitForEof(mixed $stream): void
    {
        stream_set_blocking($stream, false);

        $deadline = microtime(true) + 5;

        while (! feof($stream)) {
            $chunk = fread($stream, 8192);

            if ($chunk === false) {
                $this->fail('Unable to read test stream while waiting for EOF.');
            }

            if ($chunk !== '') {
                $this->fail('The stream received unexpected data while waiting for EOF.');
            }

            if (microtime(true) >= $deadline) {
                $this->fail('Timed out waiting for stream EOF.');
            }

            usleep(200);
        }
    }
}

class StreamBridgeTestHarness extends StreamBridge
{
    /**
     * Flush one pending local-socket write.
     *
     * @param resource $stream
     */
    public static function flushLocal(mixed $stream, string &$pending): bool
    {
        $progressed = false;

        static::flushPending($stream, $pending, true, 'write failed', SshException::class, $progressed);

        return $progressed;
    }

    /**
     * Flush one pending SSH-target write.
     *
     * @param resource $stream
     */
    public static function flushRemote(mixed $stream, string &$pending): bool
    {
        $progressed = false;

        static::flushPending($stream, $pending, false, 'write failed', SshException::class, $progressed);

        return $progressed;
    }
}

class StreamBridgeWriteWrapper
{
    public mixed $context;

    public static int|false $writeResult = 0;

    public static bool $eof = false;

    /**
     * Open the test stream.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /**
     * Return the configured write result.
     */
    public function stream_write(string $data): int|false
    {
        return self::$writeResult;
    }

    /**
     * Return the configured EOF state.
     */
    public function stream_eof(): bool
    {
        return self::$eof;
    }

    /**
     * Accept stream options used by the bridge.
     */
    public function stream_set_option(int $option, int $argumentOne, int $argumentTwo): bool
    {
        return true;
    }
}
