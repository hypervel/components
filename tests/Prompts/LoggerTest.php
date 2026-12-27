<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Prompts\Support\Logger;
use Hypervel\Prompts\Support\TaskFrame;
use Hypervel\Prompts\Support\Utils;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use RuntimeException;

use function fclose;
use function feof;
use function fread;
use function hrtime;
use function pcntl_fork;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function rewind;
use function str_repeat;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function usleep;

class LoggerTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    public function testWritesCompleteProtocolFrames(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $logger = new Logger('abc123', $sockets[0]);

        try {
            $logger->line('plain');
            $logger->success('done');

            $this->assertSame(TaskFrame::encode(null, 'plain'), fread($sockets[1], 10));
            $this->assertSame(TaskFrame::encode('success', 'done'), fread($sockets[1], 9));
            $this->assertNull($logger->transportFailure());
        } finally {
            fclose($sockets[0]);
            fclose($sockets[1]);
        }
    }

    public function testWritesPayloadLargerThanSocketBufferWhileReaderDrains(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $payload = str_repeat('x', 2 * 1024 * 1024);
        $pid = pcntl_fork();

        if ($pid === 0) {
            fclose($sockets[1]);
            $logger = new Logger('abc123', $sockets[0]);
            $logger->line($payload);
            fclose($sockets[0]);

            exit($logger->transportFailure() === null ? 0 : 1);
        }

        $this->assertGreaterThan(0, $pid);
        fclose($sockets[0]);
        $received = stream_get_contents($sockets[1]);
        fclose($sockets[1]);
        pcntl_waitpid($pid, $status);

        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertSame(TaskFrame::encode(null, $payload), $received);
    }

    public function testPeerClosureLatchesFailureAndStopsLaterWrites(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $logger = new Logger('abc123', $sockets[0]);
        $firstChunk = str_repeat('x', 1024 * 1024);
        fclose($sockets[1]);

        try {
            $logger->partial($firstChunk);
            $failure = $logger->transportFailure();

            $this->assertNotNull($failure);

            $logger->line('ignored');
            $logger->partial(' ignored');

            $this->assertSame($failure, $logger->transportFailure());
        } finally {
            fclose($sockets[0]);
        }
    }

    public function testNoReaderTimesOutAfterOneWindowFollowingAPartialWrite(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $logger = new Logger('abc123', $sockets[0], 1.0);
        $payload = str_repeat('x', 8 * 1024 * 1024);
        $startedAt = hrtime(true);

        try {
            $logger->line($payload);
            $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;

            $this->assertSame(
                'The prompt renderer timed out while receiving output.',
                $logger->transportFailure()?->getMessage(),
            );
            $this->assertLessThan(2.0, $elapsed);

            stream_set_blocking($sockets[1], false);
            $received = stream_get_contents($sockets[1]);

            $this->assertNotSame('', $received);
            $this->assertLessThan(strlen(TaskFrame::encode(null, $payload)), strlen($received));
        } finally {
            fclose($sockets[0]);
            fclose($sockets[1]);
        }
    }

    public function testProgressingReaderMayExceedTheNoProgressWindow(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $payload = str_repeat('x', 2 * 1024 * 1024);
        $pid = pcntl_fork();

        if ($pid === 0) {
            fclose($sockets[0]);
            $received = '';

            while (! feof($sockets[1])) {
                usleep(5_000);
                $chunk = fread($sockets[1], 8192);

                if ($chunk !== false) {
                    $received .= $chunk;
                }
            }

            fclose($sockets[1]);

            exit($received === TaskFrame::encode(null, $payload) ? 0 : 1);
        }

        $this->assertGreaterThan(0, $pid);
        fclose($sockets[1]);
        $logger = new Logger('abc123', $sockets[0], 1.0);
        $startedAt = hrtime(true);
        $logger->line($payload);
        fclose($sockets[0]);
        pcntl_waitpid($pid, $status);
        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;

        $this->assertGreaterThan(1.0, $elapsed);
        $this->assertNull($logger->transportFailure());
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    public function testRestoresTheOriginalBlockingModeAfterATimedOutWrite(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $logger = new Logger('abc123', $sockets[0], 0.5);

        try {
            $logger->line(str_repeat('x', 1024 * 1024));

            $this->assertNotNull($logger->transportFailure());
            $this->assertTrue(stream_get_meta_data($sockets[0])['blocked']);
        } finally {
            fclose($sockets[0]);
            fclose($sockets[1]);
        }
    }

    public function testLeavesANonBlockingStreamNonBlocking(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($sockets[0], false);

        try {
            Utils::writeAll($sockets[0], "output\n", 0.5);

            $this->assertFalse(stream_get_meta_data($sockets[0])['blocked']);

            // A timed-out write must not silently hand back a blocking stream either.
            try {
                Utils::writeAll($sockets[0], str_repeat('x', 1024 * 1024), 0.5);
            } catch (RuntimeException) {
                // The timeout is the point of the payload; the mode is what matters here.
            }

            $this->assertFalse(stream_get_meta_data($sockets[0])['blocked']);
        } finally {
            fclose($sockets[0]);
            fclose($sockets[1]);
        }
    }

    public function testWritesAnEntirePayloadToAnInMemoryStream(): void
    {
        $stream = fopen('php://memory', 'w+');
        $payload = str_repeat('prompt output ', 1024);

        Utils::writeAll($stream, $payload);
        rewind($stream);

        $this->assertSame($payload, stream_get_contents($stream));

        fclose($stream);
    }

    public function testDoesNotThrowWhenConstructedWithoutSocket(): void
    {
        $logger = new Logger('abc123');

        $logger->line('hello');
        $logger->partial('streamed ');
        $logger->commitPartial();
        $logger->success('done');
        $logger->warning('careful');
        $logger->error('broken');
        $logger->label('Updated');
        $logger->subLabel('detail');

        $this->assertNull($logger->transportFailure());
    }

    public function testPartialWritesOnlyTheNewChunk(): void
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $logger = new Logger('abc123', $sockets[0]);

        try {
            $logger->partial('first');
            $logger->partial(' second');
            $logger->commitPartial();

            $this->assertSame(TaskFrame::encode('partial', 'first'), fread($sockets[1], 10));
            $this->assertSame(TaskFrame::encode('partial', ' second'), fread($sockets[1], 12));
            $this->assertSame(TaskFrame::encode('commitpartial', ''), fread($sockets[1], 5));
        } finally {
            fclose($sockets[0]);
            fclose($sockets[1]);
        }
    }

    public function testRejectsUnknownProtectedTypesBeforeWriting(): void
    {
        $stream = fopen('php://memory', 'w+');
        $logger = new class('abc123', $stream) extends Logger {
            public function debug(string $message): void
            {
                $this->write($message, 'debug');
            }
        };

        try {
            $logger->debug('message');
            $this->fail('Expected the unknown message type to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('Unknown task message type [debug].', $exception->getMessage());
        }

        rewind($stream);
        $this->assertSame('', stream_get_contents($stream));
        fclose($stream);
    }
}
