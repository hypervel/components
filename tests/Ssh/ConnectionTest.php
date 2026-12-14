<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Closure;
use ErrorException;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Ssh\Command\CommandString;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Events\CommandExecuted;
use Hypervel\Ssh\Events\CommandFailed;
use Hypervel\Ssh\Events\FileTransferFailed;
use Hypervel\Ssh\Events\FileUploaded;
use Hypervel\Ssh\Events\TerminalOpened;
use Hypervel\Ssh\Events\TunnelOpened;
use Hypervel\Ssh\Exceptions\CommandException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Exceptions\SudoAuthenticationException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\Sftp\FileAttributes;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\Support\Deadline;
use Hypervel\Ssh\Support\TargetIdentity;
use Hypervel\Support\Sleep;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function array_key_first;
use function array_shift;
use function dirname;
use function file_put_contents;
use function fseek;
use function ftell;
use function function_exists;
use function fwrite;
use function ini_set;
use function is_dir;
use function is_file;
use function is_int;
use function is_resource;
use function lstat;
use function ltrim;
use function print_r;
use function rewind;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function stream_get_contents;
use function stream_wrapper_unregister;
use function strlen;
use function substr;

class ConnectionTest extends TestCase
{
    use VerifiesDoubles;

    protected string $tempDir;

    protected Filesystem $filesystem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir('SshConnectionTest');
        $this->filesystem->deleteDirectory($this->tempDir);
        mkdir($this->tempDir, 0777, true);
        FilesystemFunctions::reset();
    }

    protected function tearDown(): void
    {
        FilesystemFunctions::reset();
        $this->filesystem->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    /**
     * Assert command events are guarded and include output only when configured.
     */
    public function testRunDispatchesGuardedCommandExecutedEvent(): void
    {
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(CommandExecuted::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::capture($event));

        $connection = new ConnectionHarness(
            result: CommandResult::success('stdout', 'stderr', 'uptime'),
            events: $dispatcher,
            monotonicTimes: [100.0, 100.125],
        );

        $result = $connection->run($this->context(), 'uptime');

        $this->assertInstanceOf(CommandExecuted::class, $event);
        $this->assertSame('operation-1', $event->operationId);
        $this->assertSame('node.internal', $event->target->host);
        $this->assertSame('uptime', $event->command);
        $this->assertSame(0, $event->exitCode);
        $this->assertSame(125.0, $event->durationMs);
        $this->assertSame('stdout', $event->stdout);
        $this->assertSame('stderr', $event->stderr);

        $this->assertTrue($result->successful());
    }

    /**
     * Assert failed command results dispatch failure events without throwing.
     */
    public function testRunDispatchesCommandFailedEventForFailedExitCode(): void
    {
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(CommandFailed::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::capture($event));

        $connection = new ConnectionHarness(
            result: CommandResult::failure(2, 'private output', 'private errors', 'false'),
            events: $dispatcher,
            captureOutputInEvents: false,
        );

        $result = $connection->run($this->context(), 'false');
        $this->assertTrue($result->failed());
        $this->assertSame('private output', $result->output());
        $this->assertInstanceOf(CommandFailed::class, $event);
        $this->assertSame('The SSH command [false] failed with exit code [2].', $event->exception->getMessage());
        $this->assertInstanceOf(CommandException::class, $event->exception);
        $this->assertSame('', $event->exception->result()?->output());
        $this->assertSame('', $event->exception->result()?->errorOutput());
    }

    /**
     * Assert command reads distinguish transport errors from backpressure and EOF.
     */
    public function testCommandReadsDistinguishErrorsFromEmptyReads(): void
    {
        $this->assertTrue(stream_wrapper_register('ssh-command-read', ConnectionReadStreamWrapper::class));

        try {
            $connection = new ConnectionReadHarness;
            $backpressureStream = fopen('ssh-command-read://backpressure', 'r');
            $eofStream = fopen('ssh-command-read://eof', 'r');

            $this->assertIsResource($backpressureStream);
            $this->assertIsResource($eofStream);
            $this->assertSame(['', true], $connection->readStream($backpressureStream));
            $this->assertSame(['', false], $connection->readStream($eofStream));

            $errorStream = fopen('ssh-command-read://error', 'r');
            $this->assertIsResource($errorStream);

            $this->expectException(CommandException::class);
            $this->expectExceptionMessage('Unable to read from the SSH command channel.');

            $connection->readStream($errorStream);
        } finally {
            stream_wrapper_unregister('ssh-command-read');
        }
    }

    /**
     * Assert a failed stderr acquisition closes the command stream acquired first.
     */
    public function testCommandClosesStdoutWhenStderrCannotBeOpened(): void
    {
        $stdout = fopen('php://temp', 'r+');
        $this->assertIsResource($stdout);
        $connection = new ConnectionCommandHarness($stdout, null, stderrAvailable: false);

        try {
            $connection->execute();
            $this->fail('Expected stderr acquisition to fail.');
        } catch (CommandException $exception) {
            $this->assertSame('The SSH command [cat] stderr stream could not be opened.', $exception->getMessage());
        }

        $this->assertFalse(is_resource($stdout));
    }

    /**
     * Assert finite commands signal stdin EOF even when no input was supplied.
     */
    public function testCommandSignalsEofWhenInputIsNull(): void
    {
        Sleep::fake();
        $stdout = fopen('php://temp', 'r+');
        $stderr = fopen('php://temp', 'r+');
        $this->assertIsResource($stdout);
        $this->assertIsResource($stderr);
        $connection = new ConnectionCommandHarness($stdout, $stderr);

        $result = $connection->execute();

        $this->assertTrue($result->successful());
        $this->assertSame(1, $connection->eofCalls);
        $this->assertSame([], $connection->signals);
        Sleep::assertNeverSlept();
    }

    /**
     * Assert command input is exact-written before stdin EOF is signalled.
     */
    public function testCommandWritesCompleteInputBeforeSignallingEof(): void
    {
        $stdout = fopen('php://temp', 'r+');
        $stderr = fopen('php://temp', 'r+');
        $this->assertIsResource($stdout);
        $this->assertIsResource($stderr);
        $connection = new ConnectionCommandHarness($stdout, $stderr, captureInputAtEof: true);

        $connection->execute('command input');

        $this->assertSame('command input', $connection->inputAtEof);
    }

    /**
     * Assert failing to signal stdin EOF fails the command and closes both streams.
     */
    public function testCommandRejectsFailedEofSignal(): void
    {
        $stdout = fopen('php://temp', 'r+');
        $stderr = fopen('php://temp', 'r+');
        $this->assertIsResource($stdout);
        $this->assertIsResource($stderr);
        $connection = new ConnectionCommandHarness($stdout, $stderr, eofResult: false);

        try {
            $connection->execute();
            $this->fail('Expected stdin EOF signalling to fail.');
        } catch (CommandException $exception) {
            $this->assertSame('Unable to signal EOF to the SSH command channel.', $exception->getMessage());
        }

        $this->assertSame(function_exists('ssh2_send_signal') ? ['TERM'] : [], $connection->signals);
        $this->assertFalse(is_resource($stdout));
        $this->assertFalse(is_resource($stderr));
    }

    /**
     * Assert finalizing stdin cannot discard output produced while input is written.
     */
    public function testCommandPreservesOutputProducedBeforeEof(): void
    {
        ConnectionCommandOutputStreamWrapper::reset();
        $this->assertTrue(stream_wrapper_register('ssh-command-output', ConnectionCommandOutputStreamWrapper::class));
        $stdout = null;
        $stderr = null;

        try {
            $stdout = fopen('ssh-command-output://stdout', 'r+');
            $stderr = fopen('php://temp', 'r+');
            $this->assertIsResource($stdout);
            $this->assertIsResource($stderr);
            $connection = new ConnectionCommandHarness($stdout, $stderr);

            $result = $connection->execute('input');

            $this->assertSame('early output', $result->output());
        } finally {
            if (is_resource($stderr)) {
                fclose($stderr);
            }

            if (is_resource($stdout)) {
                fclose($stdout);
            }

            stream_wrapper_unregister('ssh-command-output');
        }
    }

    /**
     * Assert command streaming forwards every chunk without retaining output.
     */
    public function testCommandStreamingCanDisableOutputCapture(): void
    {
        $stdout = fopen('php://temp', 'r+');
        $stderr = fopen('php://temp', 'r+');
        $this->assertIsResource($stdout);
        $this->assertIsResource($stderr);
        $expectedStdout = str_repeat('stdout-', 4096);
        $expectedStderr = str_repeat('stderr-', 4096);
        fwrite($stdout, $expectedStdout);
        fwrite($stderr, $expectedStderr);
        rewind($stdout);
        rewind($stderr);
        $received = [StreamType::Stdout->value => '', StreamType::Stderr->value => ''];

        try {
            $connection = Double::for(new ConnectionReadHarness)->passthru();
            $connection->expects('callSsh2')->with('ssh2_send_eof', $stdout)->returns(true);
            [$capturedStdout, $capturedStderr] = $connection->readStreams(
                $stdout,
                $stderr,
                function (StreamType $stream, string $chunk) use (&$received): void {
                    $received[$stream->value] .= $chunk;
                },
                capture: false,
            );
        } finally {
            fclose($stdout);
            fclose($stderr);
        }

        $this->assertSame('', $capturedStdout);
        $this->assertSame('', $capturedStderr);
        $this->assertSame($expectedStdout, $received[StreamType::Stdout->value]);
        $this->assertSame($expectedStderr, $received[StreamType::Stderr->value]);
    }

    /**
     * Assert capture-disabled commands omit result and event output.
     */
    public function testCaptureDisabledCommandsOmitResultAndEventOutput(): void
    {
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(CommandExecuted::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::capture($event));
        $connection = new ConnectionHarness(
            result: CommandResult::success('stdout', 'stderr', 'uptime'),
            events: $dispatcher,
        );

        $result = $connection->run($this->context(), 'uptime', capture: false);

        $this->assertInstanceOf(CommandExecuted::class, $event);
        $this->assertNull($event->stdout);
        $this->assertNull($event->stderr);

        $this->assertSame('', $result->output());
        $this->assertSame('', $result->errorOutput());
    }

    /**
     * Assert upload dispatches a guarded file-uploaded event.
     */
    public function testUploadDispatchesGuardedFileUploadedEvent(): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'payload');

        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(FileUploaded::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::capture($event));

        $connection = new TransferEventConnection(
            sftp: new ConnectionTestSftp($this->tempDir . '/remote'),
            events: $dispatcher,
        );

        $this->assertSame(7, $connection->upload($this->context(), $localPath, '/remote/file.txt'));

        $this->assertInstanceOf(FileUploaded::class, $event);
        $this->assertSame('operation-1', $event->operationId);
        $this->assertSame('/remote/file.txt', $event->remotePath);
        $this->assertSame(7, $event->bytes);
    }

    /**
     * Assert ordinary uploads apply their requested mode.
     */
    public function testUploadAppliesRequestedModeWithoutSudo(): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'payload');

        $remoteRoot = $this->tempDir . '/remote';
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(false);

        $connection = new TransferEventConnection(new ConnectionTestSftp($remoteRoot), $events);

        $this->assertSame(7, $connection->upload(
            context: $this->context(),
            localPath: $localPath,
            remotePath: '/remote/file.txt',
            mode: 0640,
        ));
        $this->assertSame(0640, fileperms($remoteRoot . '/remote/file.txt') & 0777);
    }

    /**
     * Assert privileged uploads use sudo install and clean up the temporary file.
     */
    public function testUploadCanInstallThroughSudo(): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'payload');
        chmod($localPath, 0640);

        $sftp = new ConnectionTestSftp($this->tempDir . '/remote');
        $connection = new PrivilegedUploadConnection($sftp, '/var/tmp/hypervel');

        $this->assertSame(7, $connection->upload(
            context: $this->context(),
            localPath: $localPath,
            remotePath: '/etc/app.conf',
            sudo: true,
            mode: 0644,
            owner: 'root:root',
            sudoPassword: 'secret',
        ));

        $this->assertCount(1, $connection->commands);
        $this->assertStringContainsString('sudo -S', $connection->commands[0]);
        $this->assertStringContainsString('install -m', $connection->commands[0]);
        $this->assertStringContainsString('/var/tmp/hypervel/hypervel-ssh-upload-', $connection->commands[0]);
        $this->assertStringContainsString('/etc/app.conf', $connection->commands[0]);
        $this->assertStringNotContainsString('secret', $connection->commands[0]);
        $input = $connection->inputs[0];
        $this->assertInstanceOf(SudoInput::class, $input);
        $this->assertSame('', $input->take());
        $input->filter(CommandString::SUDO_PROMPT, false);
        $this->assertSame("secret\n", $input->take());
        $this->assertSame(1, $sftp->deleteCount);

        $temporaryPath = array_key_first($sftp->modes);
        $this->assertIsString($temporaryPath);
        $this->assertSame(0600, $sftp->modes[$temporaryPath]);
        $this->assertSame('', $sftp->contentsAtChmod[$temporaryPath]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedPrivilegedUploadKeepsResultAndTraceOutputPrivate(bool $authenticationFailure): void
    {
        $sentinel = 'private-install-output';
        $localPath = $this->tempDir . '/config';
        file_put_contents($localPath, 'config');
        $result = CommandResult::failure(1, $sentinel, command: 'install fixture');
        $failure = $authenticationFailure
            ? new SudoAuthenticationException($result)
            : new CommandException($sentinel, $result);
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->with(CommandFailed::class)->returns(false);
        $events->expects('hasListeners')->with(FileTransferFailed::class)->returns(true);
        $events->expects('dispatch')->with(Argument::capture($event));
        $connection = new PrivilegedUploadConnection(new ConnectionTestSftp($this->tempDir . '/remote'), runException: $failure, events: $events);

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $connection->upload($this->context(), $localPath, '/config', sudo: true);
            $this->fail('Expected the install to fail.');
        } catch (CommandException $exception) {
            $this->assertSame($failure, $exception);
            $this->assertSame($sentinel, $exception->result()?->output());
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }

        $this->assertInstanceOf(FileTransferFailed::class, $event);
        $this->assertInstanceOf($failure::class, $event->exception);
        $this->assertSame(
            $authenticationFailure ? $failure->getMessage() : 'The SSH command [install fixture] failed with exit code [1].',
            $event->exception->getMessage(),
        );
        $this->assertSame('', $event->exception->result()?->output());
        foreach ($event->exception->getTrace() as $frame) {
            if (str_starts_with($frame['class'] ?? '', 'Hypervel\Ssh\\')) {
                $this->assertStringNotContainsString($sentinel, print_r($frame['args'] ?? [], true));
            }
        }
    }

    /**
     * Assert sudo-upload permission warnings retain the SFTP exception contract.
     */
    public function testSudoUploadPermissionWarningThrowsSftpException(): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'payload');
        $failure = new ErrorException('fileperms warning');
        FilesystemFunctions::failNext('fileperms', $failure);

        try {
            (new PrivilegedUploadConnection(new ConnectionTestSftp($this->tempDir . '/remote')))->upload(
                context: $this->context(),
                localPath: $localPath,
                remotePath: '/etc/app.conf',
                sudo: true,
            );
            $this->fail('Expected the file-permissions warning to be normalized.');
        } catch (SftpException $exception) {
            $this->assertSame("Unable to read local file permissions for [{$localPath}].", $exception->getMessage());
            $this->assertSame($failure, $exception->getPrevious());
        }
    }

    public function testSudoUploadPermissionCancellationKeepsItsIdentity(): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'payload');
        $cancellation = new CanceledException('fileperms canceled');
        FilesystemFunctions::failNext('fileperms', $cancellation);

        try {
            (new PrivilegedUploadConnection(new ConnectionTestSftp($this->tempDir . '/remote')))->upload(
                context: $this->context(),
                localPath: $localPath,
                remotePath: '/etc/app.conf',
                sudo: true,
            );
            $this->fail('Expected the file-permissions cancellation to escape.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSudoUploadCleanupPreservesInstallFailure(bool $canceled): void
    {
        $localPath = $this->tempDir . '/local.txt';
        file_put_contents($localPath, 'payload');

        $installFailure = new RuntimeException('install failed');
        $sftp = new ConnectionTestSftp($this->tempDir . '/remote');
        $sftp->deleteException = new RuntimeException('cleanup failed', previous: $canceled ? new CanceledException('Canceled.') : null);
        $connection = new PrivilegedUploadConnection($sftp, runException: $installFailure);

        try {
            $connection->upload(
                context: $this->context(),
                localPath: $localPath,
                remotePath: '/etc/app.conf',
                sudo: true,
            );
            $this->fail('Expected the sudo install to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($canceled ? $sftp->deleteException : $installFailure, $exception);
        }

        $this->assertSame(1, $sftp->deleteCount);
    }

    /**
     * Assert connections start with no open terminal channels.
     */
    public function testConnectionHasNoLiveChannelsByDefault(): void
    {
        $this->assertFalse((new Connection)->hasLiveChannels());
    }

    /**
     * Assert transfer buffer sizes must be positive.
     */
    #[DataProvider('invalidTransferBufferSizes')]
    public function testConnectionRejectsInvalidTransferBufferSize(int $bufferSize): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The SSH transfer buffer size must be positive.');

        new Connection(transferBufferSize: $bufferSize);
    }

    /**
     * Provide invalid transfer buffer sizes.
     *
     * @return array<string, array{int}>
     */
    public static function invalidTransferBufferSizes(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
        ];
    }

    /**
     * Assert the remote temporary directory cannot be empty.
     */
    public function testConnectionRejectsEmptyRemoteTemporaryDirectory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The SSH remote temporary directory must not be empty.');

        new Connection(remoteTemporaryDirectory: '');
    }

    /**
     * Assert a completed heartbeat proves liveness within its configured timeout.
     */
    public function testCompletedHeartbeatIsHealthyEvenWithANonzeroExitCode(): void
    {
        $deadline = new ConnectionHealthDeadline;
        $connection = new ConnectionHealthHarness($deadline);

        $this->assertTrue($connection->isAlive($this->context(), 2.5));
        $this->assertSame(2.5, $deadline->timeout);
    }

    public function testConnectionHealthCancellationEscapesUnchanged(): void
    {
        $cancellation = new CanceledException('health check canceled');
        $deadline = Double::for(Deadline::class)->strict();
        $deadline->expects('run')->throws($cancellation);
        $connection = new ConnectionHealthHarness($deadline);

        try {
            $connection->isAlive($this->context(), 2.5);
            $this->fail('Health checks must preserve cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testConnectionHealthFailureStillReturnsFalse(): void
    {
        $deadline = Double::for(Deadline::class)->strict();
        $deadline->expects('run')->throws(new RuntimeException('connection failed'));
        $connection = new ConnectionHealthHarness($deadline);

        $this->assertFalse($connection->isAlive($this->context(), 2.5));
    }

    /**
     * Assert SFTP handles close after successful and failed callback scopes.
     */
    public function testSftpHandlesCannotEscapeTheirCallbackScope(): void
    {
        $connection = new ConnectionResourceHarness;
        $successfulHandle = null;

        $result = $connection->sftp(function (Sftp $sftp) use (&$successfulHandle): string {
            $successfulHandle = $sftp;

            return 'completed';
        });

        $this->assertSame('completed', $result);
        $this->assertInstanceOf(Sftp::class, $successfulHandle);
        $this->assertSftpIsClosed($successfulHandle);

        $failure = new RuntimeException('callback failed');
        $failedHandle = null;

        try {
            $connection->sftp(function (Sftp $sftp) use (&$failedHandle, $failure): never {
                $failedHandle = $sftp;

                throw $failure;
            });
            $this->fail('Expected the SFTP callback to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertInstanceOf(Sftp::class, $failedHandle);
        $this->assertSftpIsClosed($failedHandle);
    }

    /**
     * Assert terminals and tunnels share the live-channel count.
     */
    public function testTerminalAndTunnelBothCountAsLiveChannels(): void
    {
        $connection = new ConnectionResourceHarness;
        $terminal = $connection->terminal($this->context());
        $tunnel = $connection->tunnel($this->context(), '127.0.0.1', 5432);

        $this->assertTrue($connection->hasLiveChannels());

        $terminal->close();

        $this->assertTrue($connection->hasLiveChannels());

        $tunnel->close();

        $this->assertFalse($connection->hasLiveChannels());
    }

    /**
     * Assert terminal options use the extension's normal argument shape.
     */
    public function testTerminalPassesOptionsToSsh2Shell(): void
    {
        $connection = new ConnectionResourceHarness;
        $terminal = $connection->terminal(
            context: $this->context(),
            term: 'screen',
            width: 120,
            height: 40,
            environment: ['LANG' => 'C'],
        );

        $this->assertSame([
            'ssh2_shell',
            true,
            'screen',
            ['LANG' => 'C'],
            120,
            40,
        ], $connection->calls[0]);

        $terminal->close();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTerminalOpenListenerFailureRestoresTheLiveChannelCount(bool $canceled): void
    {
        $failure = new RuntimeException('terminal listener failed');
        $cleanup = new RuntimeException('Channel close failed.', previous: $canceled ? new CanceledException('Canceled.') : null);
        FilesystemFunctions::failNext('fclose', $cleanup);
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(TerminalOpened::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::type(TerminalOpened::class))->throws($failure);
        $connection = new ConnectionResourceHarness($dispatcher);

        try {
            $connection->terminal($this->context());
            $this->fail('Expected the terminal listener to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($canceled ? $cleanup : $failure, $exception);
        }

        $this->assertFalse($connection->hasLiveChannels());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTunnelOpenListenerFailureRestoresTheLiveChannelCount(bool $canceled): void
    {
        $failure = new RuntimeException('tunnel listener failed');
        $cleanup = new RuntimeException('Channel close failed.', previous: $canceled ? new CanceledException('Canceled.') : null);
        FilesystemFunctions::failNext('fclose', $cleanup);
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(TunnelOpened::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::type(TunnelOpened::class))->throws($failure);
        $connection = new ConnectionResourceHarness($dispatcher);

        try {
            $connection->tunnel($this->context(), '127.0.0.1', 5432);
            $this->fail('Expected the tunnel listener to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($canceled ? $cleanup : $failure, $exception);
        }

        $this->assertFalse($connection->hasLiveChannels());
    }

    /**
     * Assert disconnect runs every callback and preserves the first failure.
     */
    public function testDisconnectRunsEveryCallbackAndPreservesTheFirstFailure(): void
    {
        $failure = new RuntimeException('first callback failed');
        $order = [];
        $connection = new Connection;
        $connection->disconnecting(function () use (&$order): void {
            $order[] = 'later cleanup';
        });
        $connection->disconnecting(function () use (&$order, $failure): void {
            $order[] = 'first failure';

            throw $failure;
        });

        try {
            $connection->disconnect();
            $this->fail('Expected disconnect cleanup to report the first callback failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(['first failure', 'later cleanup'], $order);

        $connection->disconnect();
    }

    public function testDisconnectPrioritizesWrappedCancellationAndFinishesCleanup(): void
    {
        $cancellation = new RuntimeException('Cleanup failed.', previous: new CanceledException('Canceled.'));
        $cleaned = false;
        $connection = new Connection;
        $connection->disconnecting(function () use (&$cleaned): void {
            $cleaned = true;
        });
        $connection->disconnecting(static fn () => throw $cancellation);
        $connection->disconnecting(static fn () => throw new RuntimeException('Earlier cleanup failure.'));

        try {
            $connection->disconnect();
            $this->fail('The cancellation was not propagated.');
        } catch (RuntimeException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertTrue($cleaned);
    }

    /**
     * Create a test operation context.
     */
    protected function context(): OperationContext
    {
        return new OperationContext('operation-1', null, 60, 30);
    }

    /**
     * Assert an SFTP handle has been closed.
     */
    protected function assertSftpIsClosed(Sftp $sftp): void
    {
        try {
            $sftp->exists('/app/current.txt');
            $this->fail('Expected the SFTP handle to be closed.');
        } catch (SftpException $exception) {
            $this->assertSame('The SSH SFTP handle has been closed.', $exception->getMessage());
        }
    }
}

class ConnectionResourceHarness extends Connection
{
    /**
     * @var array<int, array<int, mixed>>
     */
    public array $calls = [];

    public function __construct(?Dispatcher $events = null)
    {
        parent::__construct(session: true, events: $events);
    }

    /**
     * Return an in-memory stream for SSH resource acquisition.
     */
    protected function callSsh2(string $function, mixed ...$parameters): mixed
    {
        $this->calls[] = [$function, ...$parameters];

        return fopen('php://temp', 'r+');
    }
}

class ConnectionHarness extends Connection
{
    /**
     * @param array<int, float> $monotonicTimes
     */
    public function __construct(
        CommandResult $result,
        Dispatcher $events,
        protected array $monotonicTimes = [],
        bool $captureOutputInEvents = true,
    ) {
        parent::__construct(
            session: true,
            target: new TargetIdentity('node.internal', 22, 'deploy'),
            captureOutputInEvents: $captureOutputInEvents,
            events: $events,
        );

        $this->result = $result;
    }

    protected CommandResult $result;

    /**
     * Return a deterministic monotonic time when configured.
     */
    protected function monotonicSeconds(): float
    {
        return array_shift($this->monotonicTimes) ?? parent::monotonicSeconds();
    }

    /**
     * Return the configured command result.
     */
    protected function runCommand(
        OperationContext $context,
        string $command,
        ?callable $output,
        SudoInput|string|null $input,
        bool $pty,
        bool $capture = true,
    ): CommandResult {
        return $capture
            ? $this->result
            : new CommandResult(exitCode: $this->result->exitCode(), command: $command);
    }
}

class ConnectionHealthHarness extends Connection
{
    public function __construct(Deadline $deadline)
    {
        parent::__construct(session: true, deadline: $deadline);
    }

    /**
     * Simulate a server that accepts the channel but exits with a failure.
     */
    protected function runCommand(
        OperationContext $context,
        string $command,
        ?callable $output,
        SudoInput|string|null $input,
        bool $pty,
        bool $capture = true,
    ): CommandResult {
        return new CommandResult(exitCode: 1, command: $command);
    }
}

class ConnectionReadHarness extends Connection
{
    /**
     * Read command streams with the requested capture behavior.
     *
     * @param resource $stdout
     * @param resource $stderr
     * @return array{0: string, 1: string}
     */
    public function readStreams(
        mixed $stdout,
        mixed $stderr,
        callable $output,
        bool $capture,
    ): array {
        return $this->readCommandStreams($stdout, $stderr, $output, 30, $capture);
    }

    /**
     * Read one command-stream chunk.
     *
     * @param resource $stream
     * @return array{0: string, 1: bool}
     */
    public function readStream(mixed $stream): array
    {
        return $this->readCommandStream($stream, true);
    }
}

class ConnectionCommandHarness extends Connection
{
    public int $eofCalls = 0;

    /** @var list<string> */
    public array $signals = [];

    public string $inputAtEof = '';

    public function __construct(
        protected mixed $stdoutStream,
        protected mixed $stderrStream,
        protected bool $stderrAvailable = true,
        protected bool $eofResult = true,
        protected bool $captureInputAtEof = false,
    ) {
        parent::__construct(session: true);
    }

    /**
     * Run the command reader directly.
     */
    public function execute(?string $input = null): CommandResult
    {
        return $this->runCommand(
            new OperationContext('operation-1', null, 60, 30),
            'cat',
            null,
            $input,
            false,
        );
    }

    /**
     * Return controlled command resources and EOF results.
     */
    protected function callSsh2(string $function, mixed ...$parameters): mixed
    {
        if ($function === 'ssh2_exec') {
            return $this->stdoutStream;
        }

        if ($function === 'ssh2_fetch_stream') {
            return $this->stderrAvailable ? $this->stderrStream : false;
        }

        if ($function === 'ssh2_send_signal') {
            $this->signals[] = $parameters[1];

            return false;
        }

        if ($function === 'ssh2_send_eof') {
            ++$this->eofCalls;

            if ($this->captureInputAtEof) {
                $position = ftell($parameters[0]);
                rewind($parameters[0]);
                $this->inputAtEof = stream_get_contents($parameters[0]);

                if (is_int($position)) {
                    fseek($parameters[0], $position);
                }
            }

            return $this->eofResult;
        }

        throw new RuntimeException("Unexpected SSH2 function [{$function}].");
    }
}

class ConnectionHealthDeadline extends Deadline
{
    public float $timeout = 0.0;

    /**
     * Record the requested heartbeat deadline.
     */
    public function run(Closure $operation, int|float|null $timeout, string $description): mixed
    {
        $this->timeout = (float) $timeout;

        return $operation();
    }
}

class TransferEventConnection extends Connection
{
    public function __construct(
        protected Sftp $sftp,
        Dispatcher $events,
        string $remoteTemporaryDirectory = '/tmp',
    ) {
        parent::__construct(
            session: true,
            target: new TargetIdentity('node.internal', 22, 'deploy'),
            remoteTemporaryDirectory: $remoteTemporaryDirectory,
            events: $events,
        );
    }

    /**
     * Open a fake SFTP handle.
     */
    public function sftp(Closure $callback): mixed
    {
        try {
            return $callback($this->sftp);
        } finally {
            $this->sftp->close();
        }
    }
}

class PrivilegedUploadConnection extends TransferEventConnection
{
    /**
     * @var array<int, string>
     */
    public array $commands = [];

    /**
     * @var array<int, null|string>
     */
    public array $inputs = [];

    public function __construct(
        ConnectionTestSftp $sftp,
        string $remoteTemporaryDirectory = '/tmp',
        protected ?RuntimeException $runException = null,
        ?Dispatcher $events = null,
    ) {
        if ($events === null) {
            $events = Double::for(Dispatcher::class)->strict();
            $events->allows('hasListeners')->returns(false);
        }

        parent::__construct($sftp, $events, $remoteTemporaryDirectory);
    }

    /**
     * Run a fake command.
     */
    protected function runCommand(
        OperationContext $context,
        string $command,
        ?callable $output,
        SudoInput|string|null $input,
        bool $pty,
        bool $capture = true,
    ): CommandResult {
        if ($this->runException !== null) {
            throw $this->runException;
        }

        $this->commands[] = $command;
        $this->inputs[] = $input;

        return CommandResult::success(command: $command);
    }
}

class ConnectionTestSftp extends Sftp
{
    public int $deleteCount = 0;

    public ?RuntimeException $deleteException = null;

    /**
     * @var array<string, int>
     */
    public array $modes = [];

    /**
     * @var array<string, string>
     */
    public array $contentsAtChmod = [];

    public function __construct(
        protected string $remoteRoot,
    ) {
        parent::__construct('Resource id #1');

        if (! is_dir($this->remoteRoot)) {
            mkdir($this->remoteRoot, 0777, true);
        }
    }

    public function entryAttributes(string $remotePath): ?FileAttributes
    {
        $attributes = @lstat($this->path($remotePath));

        return $attributes === false ? null : new FileAttributes($attributes);
    }

    /**
     * Open a fake writable remote file stream.
     */
    public function writeStream(string $remotePath): mixed
    {
        $path = $this->path($remotePath);
        $directory = dirname($path);

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        return fopen($path, 'wb');
    }

    /**
     * Rename a fake remote path.
     */
    public function rename(string $from, string $to): void
    {
        rename($this->path($from), $this->path($to));
    }

    /**
     * Change a fake remote file mode.
     */
    public function chmod(string $remotePath, int $mode): void
    {
        chmod($this->path($remotePath), $mode);
        $this->modes[$remotePath] = $mode;
        $this->contentsAtChmod[$remotePath] = file_get_contents($this->path($remotePath)) ?: '';
    }

    /**
     * Delete a fake remote path.
     */
    public function delete(string $remotePath): void
    {
        ++$this->deleteCount;

        @unlink($this->path($remotePath));

        if ($this->deleteException !== null) {
            throw $this->deleteException;
        }
    }

    /**
     * Determine if a fake remote path exists.
     */
    public function exists(string $remotePath): bool
    {
        return is_file($this->path($remotePath));
    }

    /**
     * Resolve a fake remote path to a local path.
     */
    protected function path(string $remotePath): string
    {
        return $this->remoteRoot . '/' . ltrim($remotePath, '/');
    }
}

class ConnectionReadStreamWrapper
{
    public mixed $context;

    protected string $path = '';

    /**
     * Open the requested fake command stream.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->path = $path;

        return true;
    }

    /**
     * Return the requested fake read result.
     */
    public function stream_read(int $count): false|string
    {
        return str_ends_with($this->path, '/error') ? false : '';
    }

    /**
     * Determine if the fake stream reached EOF.
     */
    public function stream_eof(): bool
    {
        return str_ends_with($this->path, '/eof');
    }
}

class ConnectionCommandOutputStreamWrapper
{
    public mixed $context;

    protected static int $offset = 0;

    protected static string $output = '';

    /**
     * Reset the fake command stream.
     */
    public static function reset(): void
    {
        static::$offset = 0;
        static::$output = '';
    }

    /**
     * Open the fake command stream.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /**
     * Produce command output as soon as stdin is written.
     */
    public function stream_write(string $data): int
    {
        static::$output = 'early output';
        static::$offset = 0;

        return strlen($data);
    }

    /**
     * Read the pending command output.
     */
    public function stream_read(int $count): string
    {
        $chunk = substr(static::$output, static::$offset, $count);
        static::$offset += strlen($chunk);

        return $chunk;
    }

    /**
     * Determine if all command output has been read.
     */
    public function stream_eof(): bool
    {
        return static::$offset >= strlen(static::$output);
    }

    /**
     * Model the SSH2 channel flush that discards queued inbound output.
     */
    public function stream_flush(): bool
    {
        static::$offset = 0;
        static::$output = '';

        return true;
    }

    /**
     * Accept blocking and timeout configuration.
     */
    public function stream_set_option(int $option, int $argument1, mixed $argument2): bool
    {
        return true;
    }
}
