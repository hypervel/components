<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Command;

use Hypervel\Ssh\Command\CommandBuilder;
use Hypervel\Ssh\Command\CommandString;
use Hypervel\Ssh\Command\SudoInput;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Connection;
use Hypervel\Ssh\Exceptions\SudoAuthenticationException;
use Hypervel\Ssh\OperationContext;
use Hypervel\Ssh\Session;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use ValueError;

use function print_r;
use function var_export;

class CommandBuilderTest extends TestCase
{
    /**
     * Assert arguments are shell escaped.
     */
    public function testArgumentsAreShellEscaped(): void
    {
        $builder = new CommandBuilder($this->session(), 'systemctl');

        $command = $builder
            ->arg('restart')
            ->arg('app; rm -rf /')
            ->toString();

        $this->assertSame("'systemctl' 'restart' 'app; rm -rf /'", $command);
    }

    public function testArgumentsCannotContainNullBytes(): void
    {
        $this->expectException(ValueError::class);

        (new CommandBuilder($this->session(), 'cat'))->arg("one\0two")->toString();
    }

    /**
     * Assert executable paths are escaped as one shell token.
     */
    public function testExecutableIsEscapedAsOneShellToken(): void
    {
        $builder = new CommandBuilder($this->session(), '/opt/Deploy Tools/release;unsafe');

        $this->assertSame(
            "'/opt/Deploy Tools/release;unsafe' 'production'",
            $builder->arg('production')->toString(),
        );
    }

    /**
     * Assert command executables must not be empty.
     */
    public function testEmptyExecutableIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CommandBuilder($this->session(), '');
    }

    /**
     * Assert env vars are rendered as an inline prefix.
     */
    public function testEnvironmentVariablesAreRenderedAsInlinePrefix(): void
    {
        $builder = new CommandBuilder($this->session(), 'deploy.sh');

        $this->assertSame(
            "APP_ENV='production' RELEASE_ID='42' 'deploy.sh'",
            $builder->env(['APP_ENV' => 'production', 'RELEASE_ID' => 42])->toString(),
        );
    }

    /**
     * Assert invalid env var names are rejected.
     */
    public function testInvalidEnvironmentVariableNamesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new CommandBuilder($this->session(), 'deploy.sh'))
            ->env(['BAD-NAME' => 'value']);
    }

    /**
     * Assert run sends the built command through the session.
     */
    public function testRunSendsBuiltCommandThroughSession(): void
    {
        $connection = new CommandBuilderTestConnection;
        $builder = new CommandBuilder($this->session($connection), 'systemctl');

        $result = $builder->arg('restart')->arg('app')->run();

        $this->assertTrue($result->successful());
        $this->assertSame(["'systemctl' 'restart' 'app'"], $connection->commands);
    }

    /**
     * Assert command builders forward capture selection.
     */
    public function testRunForwardsCaptureSelection(): void
    {
        $connection = new CommandBuilderTestConnection;

        (new CommandBuilder($this->session($connection), 'uptime'))->run(capture: false);

        $this->assertSame([false], $connection->captures);
    }

    /**
     * Assert sudo wraps command and sends password through stdin.
     */
    public function testSudoWrapsCommandAndSendsPasswordThroughStdin(): void
    {
        $connection = new CommandBuilderTestConnection;
        $session = $this->session($connection);

        $result = $session->sudo(password: 'secret', user: 'postgres', tty: true)
            ->run('id', env: ['APP_ENV' => 'testing'], capture: false);

        $this->assertTrue($result->successful());
        $this->assertStringContainsString("sudo -S -p 'hypervel-sudo-password:' -u 'postgres'", $connection->commands[0]);
        $this->assertStringContainsString('APP_ENV=', $connection->commands[0]);
        $input = $connection->inputs[0];
        $this->assertInstanceOf(SudoInput::class, $input);
        $this->assertSame('', $input->take());
        $this->assertSame('', $input->filter('hypervel-sudo-', false));
        $this->assertSame('', $input->filter('password:', false));
        $this->assertSame("secret\n", $input->take());
        $this->assertSame([true], $connection->ptys);
        $this->assertSame([false], $connection->captures);
    }

    /**
     * Assert sudo builder uploads through privileged install options.
     */
    public function testSudoBuilderUploadsWithPrivilegedOptions(): void
    {
        $connection = new CommandBuilderTestConnection;
        $session = $this->session($connection);

        $this->assertSame(12, $session->sudo(password: 'secret', user: 'root')
            ->upload('/local/app.conf', '/etc/app.conf', mode: 0644, owner: 'root:root'));

        $this->assertSame([[
            'local' => '/local/app.conf',
            'remote' => '/etc/app.conf',
            'sudo' => true,
            'mode' => 0644,
            'owner' => 'root:root',
            'sudoPassword' => 'secret',
            'sudoUser' => 'root',
        ]], $connection->uploads);
    }

    /**
     * Assert command and sudo builders do not expose retained passwords.
     */
    public function testBuildersRedactRetainedSudoPasswords(): void
    {
        $session = $this->session();
        $commandBuilder = (new CommandBuilder($session, 'id'))->sudo('command-secret', 'root');
        $sudoBuilder = $session->sudo('builder-secret', 'root');

        foreach ([
            [$commandBuilder, 'command-secret'],
            [$sudoBuilder, 'builder-secret'],
        ] as [$builder, $secret]) {
            $this->assertStringNotContainsString($secret, print_r($builder, true));
            $this->assertStringNotContainsString($secret, var_export($builder, true));
        }

        $this->assertStringContainsString('id', print_r($commandBuilder, true));
        $this->assertStringContainsString('root', print_r($sudoBuilder, true));
    }

    /**
     * Assert sudo password failures surface as a typed exception.
     */
    public function testSudoPasswordFailureThrowsTypedException(): void
    {
        $connection = new CommandBuilderTestConnection;
        $connection->result = CommandResult::failure(
            exitCode: 1,
            errorOutput: CommandString::SUDO_PROMPT,
        );
        $session = $this->session($connection);

        $this->expectException(SudoAuthenticationException::class);

        $session->sudo(password: 'wrong')->run('id');
    }

    /**
     * Create a Session for a command-builder test.
     */
    protected function session(?Connection $connection = null): Session
    {
        return new Session(
            $connection ?? new CommandBuilderTestConnection,
            new OperationContext('operation-id', null, 60, 60),
        );
    }
}

class CommandBuilderTestConnection extends Connection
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
     * PTY flags sent to the fake connection.
     *
     * @var array<int, bool>
     */
    public array $ptys = [];

    /**
     * Capture selections sent to the fake connection.
     *
     * @var array<int, bool>
     */
    public array $captures = [];

    /**
     * Uploads run on the fake connection.
     *
     * @var array<int, array{local: string, remote: string, sudo: bool, mode: null|int, owner: null|string, sudoPassword: null|string, sudoUser: null|string}>
     */
    public array $uploads = [];

    public ?CommandResult $result = null;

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
        $this->commands[] = $command;
        $this->inputs[] = $input;
        $this->ptys[] = $pty;
        $this->captures[] = $capture;

        if ($input instanceof SudoInput && $this->result !== null) {
            $input->filter($this->result->errorOutput(), true);
        }

        return $this->result ?? CommandResult::success(command: $command);
    }

    /**
     * Upload a fake local file.
     */
    public function upload(
        OperationContext $context,
        string $localPath,
        string $remotePath,
        bool $sudo = false,
        ?int $mode = null,
        ?string $owner = null,
        ?string $sudoPassword = null,
        ?string $sudoUser = null,
    ): int {
        $this->uploads[] = [
            'local' => $localPath,
            'remote' => $remotePath,
            'sudo' => $sudo,
            'mode' => $mode,
            'owner' => $owner,
            'sudoPassword' => $sudoPassword,
            'sudoUser' => $sudoUser,
        ];

        return 12;
    }
}
