<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Foundation\Process;

use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Concerns\Database\InteractsWithSqliteDatabaseFile;
use Hypervel\Testbench\Foundation\Process\RemoteWebServer;
use Hypervel\Testbench\TestCase;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresOperatingSystem;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Process\Process;

use function fclose;
use function file_get_contents;
use function fsockopen;
use function hrtime;
use function parse_url;
use function str_contains;
use function stream_socket_get_name;
use function stream_socket_server;
use function usleep;

#[Group('commander')]
#[RequiresOperatingSystem('Linux|DAR')]
#[WithConfig('app.key', 'SECXIvnK5r28GVIWUAxmbBSjTsmF')]
class RemoteWebServerTest extends TestCase
{
    use InteractsWithSqliteDatabaseFile;

    #[Test]
    #[TestWith(['127.0.0.1'], 'ipv4')]
    #[TestWith(['::1'], 'ipv6')]
    public function itCanStartAndStopARemoteWebServer(string $host): void
    {
        $this->withoutSqliteDatabase(function () use ($host): void {
            $authorityHost = str_contains($host, ':') ? "[{$host}]" : $host;
            $server = new RemoteWebServer(host: $host, port: $this->getAvailablePort($host));

            try {
                $server->start();

                $process = $server->getProcess();

                $this->assertInstanceOf(Process::class, $process);
                $this->assertTrue($process->isRunning());
                $this->assertSame('Hello world', file_get_contents("http://{$authorityHost}:{$server->port}/hello-world"));
            } finally {
                $server->stop();
            }

            $stoppedProcess = $server->getProcess();

            $this->assertInstanceOf(Process::class, $stoppedProcess);
            $this->assertFalse($stoppedProcess->isRunning());
        });
    }

    #[Test]
    #[TestWith(['127.0.0.1'], 'ipv4')]
    #[TestWith(['::1'], 'ipv6')]
    public function itCannotStartWhenAServerIsAlreadyRunningOnThePort(string $host): void
    {
        $authorityHost = str_contains($host, ':') ? "[{$host}]" : $host;
        $socket = @stream_socket_server("tcp://{$authorityHost}:0", $errorNumber, $errorString);

        if ($socket === false && $host === '::1') {
            $this->markTestSkipped('IPv6 loopback is unavailable on this host.');
        }

        $this->assertNotFalse($socket, 'Unable to reserve a local TCP port.');

        $address = stream_socket_get_name($socket, false);
        $this->assertIsString($address);

        $port = parse_url("tcp://{$address}", PHP_URL_PORT);
        $this->assertIsInt($port);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIsOrContains("{$authorityHost}:{$port}");

            (new RemoteWebServer(host: $host, port: $port))->start();
        } finally {
            fclose($socket);
        }
    }

    #[Test]
    public function itThrowsUnableToStartWhenTheProcessExitsWithOutputDisabled(): void
    {
        $port = $this->getAvailablePort();

        $server = new class(port: $port) extends RemoteWebServer {
            #[Override]
            protected function createWebServerProcess(): Process
            {
                return new Process([PHP_BINARY, '-r', 'fwrite(STDERR, "boot failure"); exit(1);']);
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Unable to start web server on 127.0.0.1:{$port}.");

        $server->start();
    }

    #[Test]
    public function itStopsTheProcessWhenStartupReadinessFails(): void
    {
        $port = $this->getAvailablePort();
        $failure = new RuntimeException('Timed out waiting for web server.');

        $server = new class($failure, $port) extends RemoteWebServer {
            public function __construct(
                private readonly RuntimeException $failure,
                int $port,
            ) {
                parent::__construct(port: $port);
            }

            #[Override]
            protected function createWebServerProcess(): Process
            {
                return new Process([PHP_BINARY, '-r', 'sleep(30);']);
            }

            #[Override]
            protected function waitUntilWebserverIsRunning(): void
            {
                throw $this->failure;
            }
        };

        $caught = null;

        try {
            try {
                $server->start();
            } catch (RuntimeException $exception) {
                $caught = $exception;
            }

            $this->assertSame($failure, $caught);

            $process = $server->getProcess();

            $this->assertInstanceOf(Process::class, $process);
            $this->assertFalse($process->isRunning());
        } finally {
            $server->stop();
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function itWaitsForChildProcessesToReleaseThePortWhenStopping(): void
    {
        $port = $this->getAvailablePort();

        // The child shares the listening socket and keeps serving on it for a while after the
        // server process has exited, as orphaned server workers can.
        $server = new class(port: $port) extends RemoteWebServer {
            #[Override]
            protected function createWebServerProcess(): Process
            {
                return new Process([PHP_BINARY, '-r', <<<'PHP'
                    $socket = stream_socket_server('tcp://127.0.0.1:'.$argv[1]);
                    $parent = getmypid();
                    $serve = static function () use ($socket) {
                        if ($connection = @stream_socket_accept($socket, 0.01)) {
                            fclose($connection);
                        }
                    };

                    if (pcntl_fork() === 0) {
                        while (posix_getppid() === $parent) {
                            $serve();
                        }

                        $deadline = hrtime(true) + 500_000_000;

                        while (hrtime(true) < $deadline) {
                            $serve();
                        }

                        exit(0);
                    }

                    while (true) {
                        $serve();
                    }
                    PHP, '--', (string) $this->port]);
            }
        };

        $server->start();
        $server->stop();

        $this->assertFalse($this->isListening($port), 'The port was still bound after the server stopped.');
    }

    #[Test]
    public function itDoesNotWaitOnThePortWhenStoppingAServerThatAlreadyStopped(): void
    {
        $port = $this->getAvailablePort();

        $server = new class(port: $port) extends RemoteWebServer {
            #[Override]
            protected function createWebServerProcess(): Process
            {
                return RemoteWebServerTest::listeningProcess($this->port);
            }
        };

        $server->start();
        $server->stop();

        // Another server has since bound the port, as when the shutdown handler of a stale
        // server runs after a new server has started on the same port.
        $other = static::listeningProcess($port);
        $other->start();

        try {
            $deadline = hrtime(true) + 5_000_000_000;

            while (! $this->isListening($port) && hrtime(true) < $deadline) {
                usleep(10_000);
            }

            $this->assertTrue($this->isListening($port), 'Unable to start another server on the released port.');

            $startedAt = hrtime(true);

            $server->stop();

            $this->assertLessThan(1_000_000_000, hrtime(true) - $startedAt);
        } finally {
            $other->stop();
        }
    }

    /**
     * Create a process that serves on the given port until stopped.
     */
    public static function listeningProcess(int $port): Process
    {
        return new Process([PHP_BINARY, '-r', <<<'PHP'
            $socket = stream_socket_server('tcp://127.0.0.1:'.$argv[1]);

            while (true) {
                if ($connection = @stream_socket_accept($socket, 1)) {
                    fclose($connection);
                }
            }
            PHP, '--', (string) $port]);
    }

    /**
     * Determine if a server is accepting connections on the given port.
     */
    private function isListening(int $port): bool
    {
        $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorString, 0.1);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }

    /**
     * Get an available TCP port on the local machine.
     */
    private function getAvailablePort(string $host = '127.0.0.1'): int
    {
        $authorityHost = str_contains($host, ':') ? "[{$host}]" : $host;
        $socket = @stream_socket_server("tcp://{$authorityHost}:0", $errorNumber, $errorString);

        if ($socket === false && $host === '::1') {
            $this->markTestSkipped('IPv6 loopback is unavailable on this host.');
        }

        $this->assertNotFalse($socket, 'Unable to reserve a local TCP port.');

        try {
            $address = stream_socket_get_name($socket, false);
            $this->assertIsString($address);

            $port = parse_url("tcp://{$address}", PHP_URL_PORT);
            $this->assertIsInt($port);

            return $port;
        } finally {
            fclose($socket);
        }
    }
}
