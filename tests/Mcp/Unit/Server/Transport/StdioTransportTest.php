<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Unit\Server\Transport;

use Hypervel\Mcp\Server\Contracts\Transport;
use Hypervel\Mcp\Server\Transport\StdioTransport;
use Hypervel\Tests\TestCase;
use ReflectionClass;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

use function str_contains;

class StdioTransportTest extends TestCase
{
    public function testSetsReceiveHandler(): void
    {
        $transport = new StdioTransport;

        $handler = static function (string $message): void {};

        $transport->onReceive($handler);

        // Use reflection to check the handler was set
        $reflection = new ReflectionClass($transport);
        $property = $reflection->getProperty('handler');

        $this->assertSame($handler, $property->getValue($transport));
    }

    public function testSendsMessageToStdout(): void
    {
        $process = new Process([PHP_BINARY, __DIR__ . '/../../../Fixtures/StdioServer.php', 'send'], timeout: 5);

        try {
            $process->mustRun();
            $this->assertSame('{"test": "message"}' . PHP_EOL, $process->getOutput());
        } finally {
            $process->stop(0);
        }
    }

    public function testReportsIncompleteStandardOutputWrites(): void
    {
        $process = new Process([
            'sh', '-c', 'exec "$0" -d display_errors=stderr "$1" 1>&-',
            PHP_BINARY, __DIR__ . '/../../../Fixtures/StdioWriteFailure.php',
        ], timeout: 5);

        try {
            $this->assertNotSame(0, $process->run());
            $this->assertStringContainsString('Could not write the complete MCP message to standard output.', $process->getErrorOutput());
        } finally {
            $process->stop(0);
        }
    }

    public function testExecutesStreamCallback(): void
    {
        $transport = new StdioTransport;

        $streamExecuted = false;
        $stream = function () use (&$streamExecuted): void {
            $streamExecuted = true;
        };

        $transport->stream($stream);

        $this->assertTrue($streamExecuted);
    }

    public function testImplementsTransportInterface(): void
    {
        $transport = new StdioTransport;

        $this->assertInstanceOf(Transport::class, $transport);
    }

    // REMOVED: Windows-only inputStream() blocking-pipe test — Hypervel requires Swoole/POSIX and reads blocking STDIN directly.

    public function testReadsEveryMessageFromStdinUntilTheClientClosesIt(): void
    {
        // Swoole's hooked proc_open gives the child socket-backed standard input.
        $input = new InputStream;
        $input->write('Test ');
        $process = new Process([PHP_BINARY, __DIR__ . '/../../../Fixtures/StdioServer.php'], input: $input, timeout: 5);

        try {
            $output = '';
            $sentMessages = false;
            $runningWhileOpen = false;
            $process->start(static function (string $type, string $chunk) use ($input, $process, &$output, &$sentMessages, &$runningWhileOpen): void {
                if ($type === Process::OUT) {
                    $output .= $chunk;
                }

                if (! $sentMessages && ! $input->isClosed() && str_contains($output, "ready\n")) {
                    $sentMessages = true;
                    $input->write("message\nAnother message\n");
                } elseif (! $input->isClosed() && $output === "ready\nTest message\nAnother message\n") {
                    $runningWhileOpen = $process->isRunning();
                    $input->close();
                }
            });
            $this->assertSame(0, $process->wait());
            $this->assertTrue($runningWhileOpen);
            $this->assertSame("ready\nTest message\nAnother message\n", $process->getOutput());
        } finally {
            $input->close();
            $process->stop(0);
        }
    }
}
