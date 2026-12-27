<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Unit\Client\Transport;

use Generator;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Mcp\Client;
use Hypervel\Mcp\Client\Exceptions\TimeoutException;
use Hypervel\Mcp\Client\Transport\StdioInput;
use Hypervel\Mcp\Client\Transport\StdioTransport;
use Hypervel\Mcp\Enums\ProtocolVersion;
use Hypervel\Mcp\Exceptions\ClientException;
use Hypervel\Mcp\Schema\Implementation;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Process\Process;
use Throwable;

use function file_get_contents;
use function Hypervel\Coroutine\parallel;
use function is_file;
use function json_decode;
use function microtime;
use function str_contains;
use function strlen;
use function usleep;

class StdioTransportTest extends TestCase
{
    use VerifiesDoubles;

    protected string $directory;

    /**
     * Prepare an isolated subprocess acknowledgement directory.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = ParallelTesting::tempDir('McpStdioTransport');
        $files = new Filesystem;
        $files->deleteDirectory($this->directory);
        $files->ensureDirectoryExists($this->directory);
    }

    /**
     * Remove subprocess acknowledgements.
     */
    protected function tearDown(): void
    {
        try {
            (new Filesystem)->deleteDirectory($this->directory);
        } finally {
            parent::tearDown();
        }
    }

    public function testReceivesOutputAlreadyReadByProcessStatusChecksAndRetainsSplitFrames(): void
    {
        $transport = new InspectableStdioTransport('frames');

        try {
            $transport->connect();
            $this->assertTrue($transport->readInitialOutput());

            $this->assertSame("first\n", $transport->receive());
            $this->assertSame("second\n", $transport->receive());

            $transport->setTimeoutSeconds(0.2);
            usleep(300000);
            $transport->send('continue');

            $this->assertSame("partial-complete\n", $transport->receive());
        } finally {
            $transport->disconnect();
        }
    }

    public function testReconnectDiscardsUnreadFramesFromThePreviousProcess(): void
    {
        $transport = new InspectableStdioTransport('frames');

        try {
            $transport->connect();
            $this->assertSame("first\n", $transport->receive());
            $transport->send('continue');
            $transport->waitForExit();

            $transport->connect();

            $this->assertSame("first\n", $transport->receive());
            $this->assertSame("second\n", $transport->receive());
        } finally {
            $transport->disconnect();
        }
    }

    public function testLegacyFallbackDeliversInitializationWithoutAnotherRequest(): void
    {
        $acknowledgement = $this->directory . '/initialized.json';
        $client = new Client(new StdioTransport(PHP_BINARY, [
            __DIR__ . '/../../../Fixtures/Client/stdio-output.php',
            'legacy',
            ProtocolVersion::V2025_11_25->value,
            $acknowledgement,
        ]), new Implementation('Test client', '1.0'));

        try {
            $client->connect();
            $deadline = microtime(true) + 3;

            // Observing the file must not pump the process and accidentally deliver the notification.
            do {
                $notification = is_file($acknowledgement) ? file_get_contents($acknowledgement) : '';
                if ($notification !== '') {
                    break;
                }
                usleep(1000);
            } while (microtime(true) < $deadline);

            $this->assertNotSame('', $notification);
            $this->assertSame('notifications/initialized', json_decode($notification, true, flags: JSON_THROW_ON_ERROR)['method']);
        } finally {
            $client->disconnect();
        }
    }

    public function testReceivesTheFinalFrameAfterTheProcessHasExited(): void
    {
        $transport = new InspectableStdioTransport('final');

        try {
            $transport->connect();
            $transport->waitForExit();

            $this->assertSame("final\n", $transport->receive());
        } finally {
            $transport->disconnect();
        }
    }

    #[TestWith(['receive'])]
    #[TestWith(['send'])]
    public function testDrainsProcessDiagnosticsWhileKeepingABoundedTail(string $operation): void
    {
        $transport = new InspectableStdioTransport('diagnostics');

        try {
            $transport->connect();
            $this->assertTrue($transport->readInitialOutput());

            if ($operation === 'send') {
                $transport->send('finish');
            } else {
                $this->assertSame("partial\n", $transport->receive());
            }

            $this->assertSame('', $transport->retainedErrorOutput());
            $tail = $transport->ownedState()[3];
            $this->assertLessThanOrEqual(8192, strlen($tail));
            $this->assertStringEndsWith(':diagnostic-tail', $tail);
        } finally {
            $transport->disconnect();
        }
    }

    public function testTimesAResponseFromItsRequestNotFromTheLastOutputOfTheServer(): void
    {
        $transport = new StdioTransport(PHP_BINARY, ['-r', 'while (($line = fgets(STDIN)) !== false) { echo $line; }']);
        $transport->setTimeoutSeconds(10.0);

        try {
            $transport->connect();
            $transport->send('first');

            $this->assertSame("first\n", $transport->receive());

            $transport->setTimeoutSeconds(0.5);
            usleep(1_000_000);

            $transport->send('second');

            $this->assertSame("second\n", $transport->receive());
        } finally {
            $transport->disconnect();
        }
    }

    /**
     * @param array<int, string> $args
     */
    #[TestWith([['-r', 'sleep(5);']], 'silent')]
    #[TestWith([['-r', 'for ($i = 0; $i < 50; $i++) { fwrite(STDERR, PHP_EOL); usleep(100000); }']], 'writing to stderr')]
    #[TestWith([['-r', 'for ($i = 0; $i < 50; $i++) { echo "x"; usleep(100000); }']], 'writing an unfinished line')]
    public function testTimesOutAServerThatDoesNotAnswer(array $args): void
    {
        $transport = new StdioTransport(PHP_BINARY, $args);
        $transport->setTimeoutSeconds(0.5);
        $caught = null;

        try {
            $transport->connect();
            $transport->send('anybody there?');
            $startedAt = microtime(true);

            try {
                $transport->receive();
            } catch (TimeoutException $exception) {
                $caught = $exception;
            }

            $elapsed = microtime(true) - $startedAt;
        } finally {
            $transport->disconnect();
        }

        $this->assertInstanceOf(TimeoutException::class, $caught);
        $this->assertSame('Timed out while waiting for server response.', $caught->getMessage());
        $this->assertGreaterThanOrEqual(0.5, $elapsed);
        $this->assertLessThan(2.0, $elapsed);
    }

    public function testWaitsForAsLongAsItTakesWhenTheTimeoutIsZero(): void
    {
        $transport = new StdioTransport(PHP_BINARY, ['-r', 'fwrite(STDERR, "preparing response\n"); usleep(300000); echo fgets(STDIN);']);
        $transport->setTimeoutSeconds(0);

        try {
            $transport->connect();
            $transport->send('slow');

            $this->assertSame("slow\n", $transport->receive());
        } finally {
            $transport->disconnect();
        }
    }

    public function testKeepsOutputTheServerWritesBetweenRequests(): void
    {
        $transport = new StdioTransport(PHP_BINARY, ['-r', 'while (($line = fgets(STDIN)) !== false) { echo $line; usleep(100000); echo "late\n"; }']);
        $transport->setTimeoutSeconds(10.0);

        try {
            $transport->connect();
            $transport->send('first');

            $this->assertSame("first\n", $transport->receive());

            usleep(500_000);

            $transport->send('second');

            $this->assertSame("late\n", $transport->receive());
            $this->assertSame("second\n", $transport->receive());
        } finally {
            $transport->disconnect();
        }
    }

    public function testDoesNotKeepTheOutputItHasAlreadyReturned(): void
    {
        $transport = new class(PHP_BINARY, ['-r', 'while (($line = fgets(STDIN)) !== false) { fwrite(STDERR, "log\n"); echo $line; }']) extends StdioTransport {
            /**
             * Get the running subprocess.
             */
            public function process(): ?Process
            {
                return $this->process;
            }
        };
        $transport->setTimeoutSeconds(10.0);

        try {
            $transport->connect();

            foreach (['first', 'second'] as $message) {
                $transport->send($message);

                $this->assertSame("{$message}\n", $transport->receive());
                $this->assertSame('', $transport->process()?->getOutput());
                $this->assertSame('', $transport->process()?->getErrorOutput());
            }
        } finally {
            $transport->disconnect();
        }
    }

    public function testReportsTheStderrOfAServerThatExitsBeforeAnswering(): void
    {
        $transport = new InspectableStdioTransport('incomplete');
        $caught = null;

        try {
            $transport->connect();
            $transport->receive();
        } catch (ClientException $exception) {
            $caught = $exception;
        } finally {
            $transport->disconnect();
        }

        $this->assertInstanceOf(ClientException::class, $caught);
        $this->assertStringContainsString('closed its output before sending a complete response. stderr: ', $caught->getMessage());
        $this->assertStringEndsWith(':diagnostic-tail', $caught->getMessage());
        $this->assertStringNotContainsString('discarded-prefix:', $caught->getMessage());
        $this->assertLessThan(8500, strlen($caught->getMessage()));
    }

    #[TestWith([false, false], 'direct disconnect')]
    #[TestWith([true, false], 'wrapped disconnect')]
    #[TestWith([true, true], 'wrapped cleanup after failed receive')]
    public function testDisconnectDetachesOwnedStateBeforePropagatingCancellation(bool $wrapped, bool $receive): void
    {
        $cancellation = $wrapped
            ? new RuntimeException('Stop cleanup failed.', previous: new CanceledException)
            : new CanceledException('Stop canceled.');
        $process = Double::for(Process::class)->strict();
        // Symfony's destructor calls stop(0) when the double is released.
        $process->allows('stop')->with(0.0)->returns(0);

        if ($receive) {
            $process->expects('getStartTime')->returns(microtime(true));
            $process->expects('setTimeout');
            $process->expects('getIterator')->resolves(static function (): Generator {
                yield from [];
            });
        }

        $process->expects('isRunning')->returns(true);
        $process->expects('stop')->with(0.1, null)->ordered()->throws($cancellation);
        $process->expects('stop')->with(0.0, null)->ordered()->returns(0);
        $input = new StdioInput;
        $transport = new InspectableStdioTransport('silent');
        $transport->installProcess($process, $input);
        $caught = null;

        try {
            $receive ? $transport->receive() : $transport->disconnect();
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);
        $this->assertFalse($input->valid());
        $this->assertSame([null, null, '', ''], $transport->ownedState());
        $transport->disconnect();
    }

    public function testConcurrentCallsSerializeWhileTheActiveExchangeCanAnswerServerRequests(): void
    {
        $client = (new Client(new InspectableStdioTransport('protocol'), new Implementation('Test client', '1.0')))
            ->withProtocolVersion(ProtocolVersion::LATEST);

        try {
            $client->connect();
            $results = parallel([
                fn (): string => $client->callTool('first')->text(),
                fn (): string => $client->callTool('second')->text(),
            ]);

            $this->assertSame(['first', 'second'], $results);
        } finally {
            $client->disconnect();
        }
    }
}

class InspectableStdioTransport extends StdioTransport
{
    /**
     * Create a transport using the local output fixture.
     */
    public function __construct(string $mode)
    {
        parent::__construct(PHP_BINARY, [__DIR__ . '/../../../Fixtures/Client/stdio-output.php', $mode, ProtocolVersion::LATEST->value]);
        $this->setTimeoutSeconds(2);
    }

    /**
     * Read subprocess output before the transport starts consuming it.
     */
    public function readInitialOutput(): bool
    {
        $this->process->setTimeout(3);

        return $this->process->waitUntil(fn (): bool => str_contains($this->process->getOutput(), 'partial'));
    }

    /**
     * Wait for the fixture to finish before reading its final frame.
     */
    public function waitForExit(): void
    {
        $this->process->setTimeout(3);
        $this->process->wait();
    }

    /**
     * Read diagnostics still retained by Symfony's process buffer.
     */
    public function retainedErrorOutput(): string
    {
        return $this->process->getErrorOutput();
    }

    /**
     * Install owned state for the cleanup regression.
     */
    public function installProcess(Process $process, StdioInput $input): void
    {
        $this->process = $process;
        $this->input = $input;
        $this->buffer = 'partial';
        $this->stderr = 'diagnostic';
    }

    /**
     * Get the transport's retained resources and output.
     */
    public function ownedState(): array
    {
        return [$this->process, $this->input, $this->buffer, $this->stderr];
    }
}
