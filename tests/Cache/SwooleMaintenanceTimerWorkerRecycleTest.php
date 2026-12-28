<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Hypervel\Contracts\Process\InvokedProcess;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Process\Factory as ProcessFactory;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Swoole\Coroutine\Http\Client;

use function dirname;
use function fclose;
use function file_get_contents;
use function is_file;
use function is_string;
use function microtime;
use function mkdir;
use function str_contains;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrpos;
use function strtolower;
use function substr;
use function substr_count;
use function usleep;

class SwooleMaintenanceTimerWorkerRecycleTest extends TestCase
{
    protected string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('SwooleMaintenanceTimerWorkerRecycleTest');
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testOwnedCacheTimersDoNotDelayWorkerRecycle(): void
    {
        $port = $this->reservePort();
        $statePath = $this->tempDir . '/state.log';
        $logPath = $this->tempDir . '/swoole.log';
        $process = (new ProcessFactory)->start([
            PHP_BINARY,
            __DIR__ . '/Fixtures/SwooleMaintenanceTimerRecycleServer.php',
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            (string) $port,
            $statePath,
            $logPath,
        ]);

        try {
            $this->waitForState(
                $process,
                $statePath,
                static fn (string $state): bool => substr_count($state, "start\n") >= 1,
            );

            $client = new Client('127.0.0.1', $port);
            $this->assertTrue($client->get('/'));
            $this->assertSame('ok', $client->body);
            $client->close();

            $this->waitForState(
                $process,
                $statePath,
                static fn (string $state): bool => str_contains($state, "exit\n")
                    && substr_count($state, "start\n") >= 2,
            );
        } finally {
            // Give the server time to shut down its workers before inspecting its logs.
            $process->stop(2);
        }

        $output = strtolower(
            $process->output()
            . $process->errorOutput()
            . (is_file($logPath) ? file_get_contents($logPath) : '')
        );

        $this->assertStringNotContainsString('worker exit timeout', $output);
        $this->assertStringNotContainsString('forced to terminate', $output);
    }

    private function waitForState(InvokedProcess $process, string $statePath, callable $condition): void
    {
        $deadline = microtime(true) + 5;

        do {
            $state = is_file($statePath) ? file_get_contents($statePath) : '';

            if (is_string($state) && $condition($state)) {
                return;
            }

            if (! $process->running()) {
                $this->fail('The Swoole timer recycle server exited early: ' . $process->errorOutput());
            }

            usleep(10_000);
        } while (microtime(true) < $deadline);

        $this->fail('Timed out waiting for the Swoole timer recycle state.');
    }

    private function reservePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);

        if ($socket === false) {
            $this->fail("Unable to reserve a local TCP port: {$errorMessage} ({$errorNumber}).");
        }

        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        if (! is_string($address)) {
            $this->fail('Unable to determine the reserved TCP port.');
        }

        return (int) substr($address, strrpos($address, ':') + 1);
    }
}
