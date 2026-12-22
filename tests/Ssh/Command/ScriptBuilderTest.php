<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Command;

use Closure;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Events\ScriptExecuted;
use Hypervel\Ssh\Events\ScriptFailed;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\Sftp\Sftp;
use Hypervel\Ssh\Support\TargetIdentity;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function array_keys;
use function array_values;
use function print_r;
use function var_export;

class ScriptBuilderTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert stdin-mode script command is built with args and env.
     */
    public function testScriptCommandIsBuiltForStdinMode(): void
    {
        $session = $this->session();

        $command = $session
            ->script('echo "$RELEASE_ID"')
            ->shell('/bin/bash')
            ->args(['42'])
            ->env(['RELEASE_ID' => 42])
            ->command();

        $this->assertSame("RELEASE_ID='42' '/bin/bash' '-s' '--' '42'", $command);
    }

    /**
     * Assert run sends script contents as stdin.
     */
    public function testRunSendsScriptContentsAsStdin(): void
    {
        $connection = new ScriptBuilderTestConnection;
        $session = $this->session($connection);

        $result = $session->script('echo ok')->run(capture: false);

        $this->assertTrue($result->successful());
        $this->assertSame(["'/bin/bash' '-s' '--'"], $connection->commands);
        $this->assertSame(['echo ok'], $connection->inputs);
        $this->assertSame([false], $connection->captures);
    }

    /**
     * Assert script builders do not expose retained contents.
     */
    public function testScriptBuilderRedactsRetainedContents(): void
    {
        $script = $this->session()->script('secret script contents')->shell('/bin/zsh');

        $this->assertStringNotContainsString('secret script contents', print_r($script, true));
        $this->assertStringNotContainsString('secret script contents', var_export($script, true));
        $this->assertStringContainsString('/bin/zsh', print_r($script, true));
    }

    /**
     * Assert file-mode script uploads, chmods, runs, and deletes a temporary file.
     */
    public function testRunAsTemporaryFileUploadsRunsAndDeletesScript(): void
    {
        $connection = new ScriptBuilderTestConnection(remoteTemporaryDirectory: '/var/tmp/ssh');
        $session = $this->session($connection);

        $result = $session->script('echo ok')
            ->asTemporaryFile()
            ->args(['42'])
            ->env(['RELEASE_ID' => 42])
            ->run(capture: false);

        $this->assertTrue($result->successful());
        $this->assertMatchesRegularExpression("/^RELEASE_ID='42' '\\/bin\\/bash' '\\/var\\/tmp\\/ssh\\/hypervel-ssh-script-[a-f0-9]{16}\\.sh' '42'$/", $connection->commands[0]);
        $this->assertSame(['echo ok'], array_values($connection->sftp->writeHistory));
        $this->assertSame([0700], array_values($connection->sftp->modes));
        $this->assertSame(array_keys($connection->sftp->modes), $connection->sftp->deleted);
        $this->assertSame([false], $connection->captures);
    }

    /**
     * Assert a temporary-script directory can override the configured default.
     */
    public function testExplicitTemporaryDirectoryOverridesConfiguredDefault(): void
    {
        $connection = new ScriptBuilderTestConnection(remoteTemporaryDirectory: '/var/tmp/ssh');

        $command = $this->session($connection)
            ->script('echo ok')
            ->asTemporaryFile('/opt/ssh/scripts')
            ->command();

        $this->assertMatchesRegularExpression(
            "/^'\\/bin\\/bash' '\\/opt\\/ssh\\/scripts\\/hypervel-ssh-script-[a-f0-9]{16}\\.sh'$/",
            $command,
        );
    }

    /**
     * Assert temporary-script cleanup does not replace the execution failure.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTemporaryScriptCleanupPreservesExecutionFailure(bool $canceled): void
    {
        $executionFailure = new RuntimeException('execution failed');
        $connection = new ScriptBuilderTestConnection(runException: $executionFailure);
        $connection->sftp->deleteException = new RuntimeException('cleanup failed', previous: $canceled ? new CanceledException : null);

        try {
            $this->session($connection)->script('echo ok')->asTemporaryFile()->run();
            $this->fail('Expected script execution to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($canceled ? $connection->sftp->deleteException : $executionFailure, $exception);
        }

        $this->assertCount(1, $connection->sftp->deleted);
    }

    /**
     * Assert successful scripts dispatch guarded lifecycle events.
     */
    public function testRunDispatchesScriptExecutedEvent(): void
    {
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(ScriptExecuted::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::type(ScriptExecuted::class));

        $connection = new ScriptBuilderTestConnection(events: $dispatcher);
        $session = $this->session($connection);

        $this->assertTrue($session->script('echo ok')->run()->successful());
    }

    public function testThrowingFailureListenerPreservesScriptCancellation(): void
    {
        $failure = new RuntimeException('cleanup failed', previous: new CanceledException);
        $listenerFailure = new RuntimeException('listener failed');
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(ScriptFailed::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::type(ScriptFailed::class))->throws($listenerFailure);
        $connection = new ScriptBuilderTestConnection(events: $dispatcher, runException: $failure);

        try {
            $this->session($connection)->script('echo ok')->run();
            $this->fail('The listener failure should escape.');
        } catch (RuntimeException $exception) {
            $this->assertSame($listenerFailure, $exception);
            $this->assertTrue(Coroutine::causedByCancellation($exception));
        }
    }

    /**
     * Assert failed script results dispatch guarded failure events.
     */
    public function testRunDispatchesScriptFailedEventForFailedExitCode(): void
    {
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->expects('hasListeners')->with(ScriptFailed::class)->returns(true);
        $dispatcher->expects('dispatch')->with(Argument::capture($event));

        $connection = new ScriptBuilderTestConnection(
            result: CommandResult::failure(exitCode: 2, command: 'script'),
            events: $dispatcher,
        );
        $session = $this->session($connection);

        $this->assertTrue($session->script('exit 2')->run()->failed());
        $this->assertInstanceOf(ScriptFailed::class, $event);
        $this->assertSame('The SSH script failed with exit code [2].', $event->exception->getMessage());
    }

    /**
     * Create a Session for a script-builder test.
     */
    protected function session(?Connection $connection = null): Session
    {
        return new Session(
            $connection ?? new ScriptBuilderTestConnection,
            new OperationContext('operation-1', null, 60, 60),
        );
    }
}

class ScriptBuilderTestConnection extends Connection
{
    /**
     * Commands run on the fake connection.
     *
     * @var array<int, string>
     */
    public array $commands = [];

    /**
     * Stdin payloads sent to the fake connection.
     *
     * @var array<int, null|string>
     */
    public array $inputs = [];

    /**
     * Capture selections sent to the fake connection.
     *
     * @var array<int, bool>
     */
    public array $captures = [];

    public ScriptBuilderTestSftp $sftp;

    public function __construct(
        protected CommandResult $result = new CommandResult(0),
        ?Dispatcher $events = null,
        protected ?RuntimeException $runException = null,
        string $remoteTemporaryDirectory = '/tmp',
    ) {
        parent::__construct(
            target: new TargetIdentity('node.internal', 22, 'deploy'),
            remoteTemporaryDirectory: $remoteTemporaryDirectory,
            events: $events,
        );

        $this->sftp = new ScriptBuilderTestSftp;
    }

    /**
     * Run a command on the fake connection.
     */
    public function run(
        OperationContext $context,
        string $command,
        ?callable $output = null,
        SudoInput|string|null $input = null,
        bool $pty = false,
        bool $capture = true,
    ): CommandResult {
        if ($this->runException !== null) {
            throw $this->runException;
        }

        $this->commands[] = $command;
        $this->inputs[] = $input;
        $this->captures[] = $capture;

        return new CommandResult(
            exitCode: $this->result->exitCode(),
            output: $capture ? $this->result->output() : '',
            errorOutput: $capture ? $this->result->errorOutput() : '',
            command: $command,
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

class ScriptBuilderTestSftp extends Sftp
{
    public ?RuntimeException $deleteException = null;

    /**
     * @var array<string, string>
     */
    public array $written = [];

    /**
     * @var array<string, string>
     */
    public array $writeHistory = [];

    /**
     * @var array<string, int>
     */
    public array $modes = [];

    /**
     * @var array<int, string>
     */
    public array $deleted = [];

    public function __construct()
    {
        parent::__construct('Resource id #1');
    }

    /**
     * Write fake remote contents.
     */
    public function put(string $remotePath, string $contents, ?int $mode = null): void
    {
        $this->written[$remotePath] = $contents;
        $this->writeHistory[$remotePath] = $contents;

        if ($mode !== null) {
            $this->modes[$remotePath] = $mode;
        }
    }

    /**
     * Determine if a fake remote path exists.
     */
    public function exists(string $remotePath): bool
    {
        return isset($this->written[$remotePath]);
    }

    /**
     * Delete a fake remote path.
     */
    public function delete(string $remotePath): void
    {
        $this->deleted[] = $remotePath;
        unset($this->written[$remotePath]);

        if ($this->deleteException !== null) {
            throw $this->deleteException;
        }
    }
}
