<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Process;

use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

use function fclose;
use function fsockopen;
use function hrtime;
use function Hypervel\Testbench\remote;
use function is_resource;
use function register_shutdown_function;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function trim;
use function usleep;

class RemoteWebServer
{
    /**
     * The timeout in seconds to wait for the remote web server to accept connections when starting.
     */
    private const int STARTUP_TIMEOUT = 10;

    /**
     * The timeout in seconds to wait for the remote web server to release its port when stopping.
     */
    private const int SHUTDOWN_TIMEOUT = 5;

    /**
     * The process instance.
     */
    protected ?Process $process = null;

    /**
     * Construct a new web server.
     */
    public function __construct(
        public readonly string $host = '127.0.0.1',
        public readonly int $port = 8001,
        public readonly int $timeout = 6000,
    ) {
    }

    /**
     * Start a server in a separate process.
     *
     * @throws RuntimeException
     */
    public function start(): void
    {
        $this->stop();

        $this->startServer();

        register_shutdown_function(function (): void {
            $this->stop();
        });
    }

    /**
     * Stop the server.
     */
    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }

        // Only wait on a server that was still running, so a later stop (such as the shutdown
        // handler) never waits on a port that another server has bound since.
        $wasRunning = $this->process->isRunning();

        $this->process->stop();

        if ($wasRunning) {
            $this->waitUntilWebserverIsStopped();
        }
    }

    /**
     * Handle the web server startup process.
     */
    protected function startServer(): void
    {
        $this->guardHostAndPortBeforeStartingWebServer();

        $this->process = $this->createWebServerProcess();

        $this->process->disableOutput();
        $this->process->start();

        try {
            $this->waitUntilWebserverIsRunning();
        } catch (Throwable $throwable) {
            try {
                $this->stop();
            } catch (Throwable) {
                // Preserve the startup failure if stopping the process also fails.
            }

            throw $throwable;
        }
    }

    /**
     * Clear the server output.
     *
     * No-op when output was disabled at start (the default), since
     * Symfony Process redirects those streams to /dev/null.
     */
    public function clearOutput(): void
    {
        if ($this->process === null || $this->process->isOutputDisabled()) {
            return;
        }

        $this->process->clearOutput();
        $this->process->clearErrorOutput();
    }

    /**
     * Get the current process.
     */
    public function getProcess(): ?Process
    {
        return $this->process;
    }

    /**
     * Create the web server process.
     */
    protected function createWebServerProcess(): Process
    {
        $remote = remote("serve --host={$this->host} --port={$this->port}");

        $remote->setTimeout($this->timeout);

        return $remote->process;
    }

    /**
     * Format the host for socket connections and endpoint error messages.
     */
    protected function socketHost(): string
    {
        return str_contains($this->host, ':') && ! str_starts_with($this->host, '[')
            ? "[{$this->host}]"
            : $this->host;
    }

    /**
     * Wait until the web server is accepting connections.
     */
    protected function waitUntilWebserverIsRunning(): void
    {
        $host = $this->socketHost();
        $deadline = hrtime(true) + self::STARTUP_TIMEOUT * 1_000_000_000;

        do {
            $socket = @fsockopen($host, $this->port, $errorNumber, $errorString, 0.1);

            if ($socket !== false) {
                fclose($socket);

                return;
            }

            if ($this->process === null || ! $this->process->isRunning()) {
                $output = $this->process === null || $this->process->isOutputDisabled()
                    ? ''
                    : trim($this->process->getErrorOutput() . $this->process->getOutput());

                throw new RuntimeException(sprintf(
                    'Unable to start web server on %s:%d.%s',
                    $host,
                    $this->port,
                    $output === '' ? '' : "\n{$output}",
                ));
            }

            // @phpstan-ignore hypervel.rawSleep (polls an external web server process in real time until its port accepts connections)
            usleep(50_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException(sprintf(
            'Timed out waiting for web server on %s:%d after %d seconds.',
            $host,
            $this->port,
            self::STARTUP_TIMEOUT,
        ));
    }

    /**
     * Wait until the web server has released its port.
     *
     * Child processes of the web server may still hold the port after the
     * server process has exited. Until they have exited, the next server
     * started on the same port would be refused.
     */
    protected function waitUntilWebserverIsStopped(): void
    {
        $host = $this->socketHost();
        $deadline = hrtime(true) + self::SHUTDOWN_TIMEOUT * 1_000_000_000;

        do {
            $socket = @fsockopen($host, $this->port, $errorNumber, $errorString, 0.1);

            if ($socket === false) {
                return;
            }

            fclose($socket);

            // @phpstan-ignore hypervel.rawSleep (polls an external web server port in real time until it is released)
            usleep(10_000);
        } while (hrtime(true) < $deadline);
    }

    /**
     * Verify that there isn't an existing server on the host and port
     * that we want to use. Sometimes a server can be left open when
     * PHP drops out, or the user may have another service running.
     *
     * @throws RuntimeException
     */
    protected function guardHostAndPortBeforeStartingWebServer(): void
    {
        $host = $this->socketHost();

        /** @var null|false|resource $socket */
        $socket = rescue(function () use ($host) {
            $errorNumber = 0;
            $errorString = '';
            $timeout = 1;

            return @fsockopen($host, $this->port, $errorNumber, $errorString, $timeout);
        }, null, false);

        if (is_resource($socket)) {
            fclose($socket);

            $this->throwUnableToStartWebServer();
        }
    }

    /**
     * Throw when another server is already running on the configured host and port.
     *
     * @throws RuntimeException
     */
    protected function throwUnableToStartWebServer(): never
    {
        throw new RuntimeException(
            "A server is already running on {$this->socketHost()}:{$this->port}. Please stop it before proceeding.\n"
            . 'Alternatively you can change the setup for your tests to use a different host or port.'
        );
    }
}
