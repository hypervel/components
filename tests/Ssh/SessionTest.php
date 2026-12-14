<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Closure;
use Hypervel\Ssh\Command\CommandString;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Ssh\Exceptions\SudoAuthenticationException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\Terminal\Terminal;
use Hypervel\Ssh\Tunnel\Tunnel;
use Hypervel\Tests\TestCase;
use RuntimeException;

use function str_repeat;

class SessionTest extends TestCase
{
    /**
     * Assert pooled release and logical disconnect happen once.
     */
    public function testDisconnectWithReleaseIsIdempotent(): void
    {
        $connection = new SessionTestConnection;
        $releases = 0;
        $session = new Session($connection, $this->context(), function () use (&$releases): void {
            ++$releases;
        });

        $session->disconnect();
        $session->disconnect();

        $this->assertSame(1, $releases);
        $this->assertSame(1, $connection->disconnectedEvents);
        $this->assertSame(0, $connection->physicalDisconnects);
    }

    /**
     * Assert a fresh physical connection is disconnected once.
     */
    public function testDisconnectWithoutReleaseIsIdempotent(): void
    {
        $connection = new SessionTestConnection;
        $session = new Session($connection, $this->context());

        $session->disconnect();
        $session->disconnect();

        $this->assertSame(1, $connection->physicalDisconnects);
        $this->assertSame(1, $connection->disconnectedEvents);
    }

    /**
     * Assert a disconnected session rejects every operational entry point.
     */
    public function testDisconnectedSessionRejectsOperationsWithoutTouchingTheConnection(): void
    {
        $connection = new SessionTestConnection;
        $session = new Session($connection, $this->context(), static function (): void {
        });
        $session->disconnect();

        $operations = [
            'run' => fn () => $session->run('uptime'),
            'sftp' => fn () => $session->sftp(static fn (): null => null),
            'upload' => fn () => $session->upload('/local', '/remote'),
            'download' => fn () => $session->download('/remote', '/local'),
            'upload directory' => fn () => $session->uploadDirectory('/local', '/remote'),
            'sync' => fn () => $session->sync('/local', '/remote'),
            'terminal' => fn () => $session->terminal(),
            'tunnel' => fn () => $session->tunnel('127.0.0.1', 22),
            'sudo builder' => fn () => $session->sudo(),
            'command builder' => fn () => $session->command('uptime'),
            'script builder' => fn () => $session->script('echo ready'),
            'script success event' => fn () => $session->dispatchScriptExecuted(CommandResult::success(), 0.0),
            'script failure event' => fn () => $session->dispatchScriptFailed(new RuntimeException('failed'), 0.0),
        ];

        foreach ($operations as $name => $operation) {
            try {
                $operation();
                $this->fail("Expected the disconnected session to reject {$name}.");
            } catch (SshException $exception) {
                $this->assertSame('The SSH session has been disconnected.', $exception->getMessage());
            }
        }

        $this->assertSame(0, $connection->operationCalls);
    }

    /**
     * Assert a builder retained before disconnect cannot perform later I/O.
     */
    public function testBuilderRetainedBeforeDisconnectCannotRun(): void
    {
        $connection = new SessionTestConnection;
        $session = new Session($connection, $this->context(), static function (): void {
        });
        $builder = $session->command('uptime');
        $session->disconnect();

        $this->expectException(SshException::class);
        $this->expectExceptionMessage('The SSH session has been disconnected.');

        try {
            $builder->run();
        } finally {
            $this->assertSame(0, $connection->operationCalls);
        }
    }

    /**
     * Assert a release failure does not prevent logical disconnect notification.
     */
    public function testReleaseFailureRemainsPrimaryAfterLogicalDisconnectNotification(): void
    {
        $connection = new SessionTestConnection;
        $failure = new RuntimeException('release failed');
        $session = new Session($connection, $this->context(), fn () => throw $failure);

        try {
            $session->disconnect();
            $this->fail('Expected release to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame(1, $connection->disconnectedEvents);
        }

        $session->disconnect();
        $this->assertSame(1, $connection->disconnectedEvents);
    }

    /**
     * Assert capture-free sudo detects authentication failure and forwards output.
     */
    public function testCaptureFreeSudoDetectsAuthenticationFailureAndForwardsOutput(): void
    {
        $connection = new SessionCaptureConnection;
        $session = new Session($connection, $this->context());
        $output = new SessionOutputRecorder;

        try {
            $session->run(
                command: 'whoami',
                output: [$output, 'record'],
                sudoPassword: 'wrong-password',
                capture: false,
            );
            $this->fail('Expected sudo authentication to fail.');
        } catch (SudoAuthenticationException $exception) {
            $this->assertSame('', $exception->result()?->output());
            $this->assertSame('', $exception->result()?->errorOutput());
        }

        $this->assertFalse($connection->capture);
        $this->assertSame([StreamType::Stderr, StreamType::Stderr], $output->streams);
        $this->assertSame(str_repeat('x', 5000) . 'Sorry, try again.', $output->output);
    }

    /**
     * Create a test operation context.
     */
    protected function context(): OperationContext
    {
        return new OperationContext('operation-1', 'runbook-1', 60, 30);
    }
}

class SessionCaptureConnection extends Connection
{
    public bool $capture = true;

    public function __construct()
    {
    }

    /**
     * Return a capture-free sudo failure after forwarding its output.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        $this->capture = $capture;
        if ($input instanceof SudoInput) {
            $input->filter(CommandString::SUDO_PROMPT, false);
        }

        if ($output !== null) {
            $output(StreamType::Stderr, str_repeat('x', 5000));
            $output(StreamType::Stderr, 'Sorry, try again.');
        }

        return CommandResult::failure(
            output: $capture ? 'stdout' : '',
            errorOutput: $capture ? 'Sorry, try again.' : '',
            command: $command,
        );
    }
}

class SessionOutputRecorder
{
    /**
     * @var array<int, StreamType>
     */
    public array $streams = [];

    public string $output = '';

    /**
     * Record one streamed command chunk.
     */
    public function record(StreamType $stream, string $chunk): void
    {
        $this->streams[] = $stream;
        $this->output .= $chunk;
    }
}

class SessionTestConnection extends Connection
{
    public int $physicalDisconnects = 0;

    public int $disconnectedEvents = 0;

    public int $operationCalls = 0;

    public function __construct()
    {
    }

    /**
     * Disconnect the test connection.
     */
    public function disconnect(): void
    {
        ++$this->physicalDisconnects;
    }

    /**
     * Dispatch the test logical-disconnect event.
     */
    public function dispatchSessionDisconnected(OperationContext $context): void
    {
        ++$this->disconnectedEvents;
    }

    /**
     * Run a test command.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        ++$this->operationCalls;

        return CommandResult::success(command: $command);
    }

    /**
     * Open a test SFTP handle.
     */
    public function sftp(Closure $callback): mixed
    {
        ++$this->operationCalls;

        throw new RuntimeException('Unexpected SFTP call.');
    }

    /**
     * Open a test terminal.
     */
    public function terminal(
        OperationContext $context,
        string $term = 'xterm-256color',
        int $width = 80,
        int $height = 25,
        ?array $environment = null,
    ): Terminal {
        ++$this->operationCalls;

        throw new RuntimeException('Unexpected terminal call.');
    }

    /**
     * Open a test tunnel.
     */
    public function tunnel(OperationContext $context, string $host, int $port): Tunnel
    {
        ++$this->operationCalls;

        throw new RuntimeException('Unexpected tunnel call.');
    }
}
