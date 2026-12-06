<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ssh\Concerns;

use Closure;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\SshManager;
use Hypervel\Testing\ParallelTesting;
use Throwable;

use function basename;
use function bin2hex;
use function escapeshellarg;
use function exec;
use function getenv;
use function getmypid;
use function implode;
use function is_string;
use function preg_match;
use function preg_replace;
use function putenv;
use function random_bytes;
use function shell_exec;
use function str_replace;
use function trim;

trait InteractsWithSshServer
{
    protected const string SSH_CLIENT_KEYS = __DIR__ . '/../Fixtures/server/keys/clients/';

    protected const string SSH_SECOND_TENANT = 'ssh_test_b';

    protected string $sshRemoteDirectory = '';

    /**
     * Set up SSH server integration testing.
     *
     * Called automatically by Hypervel's trait lifecycle inside a coroutine;
     * test classes should not invoke this manually from PHPUnit setUp().
     */
    protected function setUpInteractsWithSshServer(): void
    {
        if (env('SSH_TEST_HOST') === null) {
            $this->markTestSkipped(
                'Set SSH_TEST_HOST to run SSH integration tests for ' . static::class
            );
        }

        if ($this->usesSshFixture()) {
            foreach (['SSH_TEST_PRIVATE_KEY_PATH', 'SSH_TEST_PRIVATE_KEY_PASSPHRASE', 'SSH_TEST_PASSWORD', 'SSH_TEST_SUDO_PASSWORD'] as $override) {
                if ((string) env($override, '') !== '') {
                    $this->fail("Set SSH_TEST_USERNAME when using {$override} for a custom server.");
                }
            }
        } elseif ($this->sshTestUsername() === '') {
            $this->fail('SSH_TEST_USERNAME must be set when SSH_TEST_HOST is configured.');
        }

        $this->sshRemoteDirectory = $this->makeSshRemoteDirectory();
        $this->sshFixtureConnection()->run('mkdir -p ' . escapeshellarg($this->sshRemoteDirectory))->throw();
    }

    /**
     * Tear down SSH server integration testing.
     *
     * Called automatically by Hypervel's trait lifecycle inside a coroutine;
     * test classes should not invoke this manually from PHPUnit tearDown().
     */
    protected function tearDownInteractsWithSshServer(): void
    {
        $firstException = null;

        if ($this->sshRemoteDirectory !== '' && env('SSH_TEST_HOST') !== null) {
            try {
                $this->sshFixtureConnection()->run('rm -rf ' . escapeshellarg($this->sshRemoteDirectory))->throw();
            } catch (Throwable $exception) {
                $firstException = $exception;
            }
        }

        $this->sshRemoteDirectory = '';

        try {
            $this->sshManager()->poolManager()->purgeAll();
        } catch (Throwable $exception) {
            $firstException ??= $exception;
        }

        if ($firstException !== null) {
            throw $firstException;
        }
    }

    /**
     * Create an ungoverned connection for remote test fixture lifecycle commands.
     */
    protected function sshFixtureConnection(): PendingConnection
    {
        // The tests themselves exercise governance; fixture mkdir/rm must not
        // make Redis trait setup or teardown ordering part of the assertion.
        return $this->sshConnection()
            ->withoutHostKeyVerification()
            ->limits(perTarget: 0, perGroup: 0, rate: 0);
    }

    /**
     * Create an SSH pending connection from integration-test environment values.
     */
    protected function sshConnection(): PendingConnection
    {
        return $this->sshConnectionTo($this->sshTestHost(), $this->sshTestPort());
    }

    /**
     * Create an SSH pending connection to an endpoint using the configured test identity.
     */
    protected function sshConnectionTo(string $host, int $port): PendingConnection
    {
        $connection = $this->sshManager()
            ->to($host)
            ->port($port)
            ->as($this->sshTestUsername());

        $path = $this->sshTestPrivateKeyPath();
        if ($path !== '') {
            return $connection->usingKey((new Filesystem)->get($path), passphrase: $this->sshTestPrivateKeyPassphrase());
        }

        if ($this->hasSshTestPassword()) {
            return $connection->usingPassword($this->sshTestPassword());
        }

        if (getenv('SSH_AUTH_SOCK')) {
            return $connection->usingAgent();
        }

        $this->fail('Configure SSH_TEST_PRIVATE_KEY_PATH, SSH_TEST_PASSWORD, or SSH_AUTH_SOCK when SSH_TEST_HOST is set.');
    }

    /**
     * Create an SSH pending connection using password authentication.
     */
    protected function sshPasswordConnection(): PendingConnection
    {
        if (! $this->hasSshTestPassword()) {
            $this->markTestSkipped('Set SSH_TEST_PASSWORD to run password SSH integration tests.');
        }

        return $this->sshManager()
            ->to($this->sshTestHost())
            ->port($this->sshTestPort())
            ->as($this->sshTestUsername())
            ->usingPassword($this->sshTestPassword());
    }

    /**
     * Create an SSH pending connection using process-agent authentication.
     */
    protected function sshAgentConnection(): PendingConnection
    {
        if (! getenv('SSH_AUTH_SOCK')) {
            $this->markTestSkipped('Set SSH_AUTH_SOCK to run agent SSH integration tests.');
        }

        return $this->sshManager()
            ->to($this->sshTestHost())
            ->port($this->sshTestPort())
            ->as($this->sshTestUsername())
            ->usingAgent();
    }

    /**
     * Run a callback with an agent that can authenticate the test user.
     */
    protected function withSshAgent(Closure $callback): mixed
    {
        $privateKeyPath = $this->sshTestPrivateKeyPath();
        if ($privateKeyPath === '') {
            $socket = getenv('SSH_AUTH_SOCK');
            if ($socket && ! $this->hasSshTestPassword()) {
                return $callback($socket);
            }

            $this->markTestSkipped('Use an unencrypted test key or agent authentication to run agent tests.');
        }

        if ($this->sshTestPrivateKeyPassphrase() !== null) {
            $this->markTestSkipped('Load the encrypted key into ssh-agent and unset the key path and password to test agent authentication.');
        }

        if (trim((string) shell_exec('command -v ssh-agent 2>/dev/null')) === ''
            || trim((string) shell_exec('command -v ssh-add 2>/dev/null')) === '') {
            $this->markTestSkipped('Install ssh-agent and ssh-add to run agent SSH integration tests.');
        }

        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('SshAgentIntegrationTest');
        $filesystem->deleteDirectory($directory);
        $filesystem->makeDirectory($directory, 0700, true, true);
        $agentKeyPath = "{$directory}/identity";
        $filesystem->copy($privateKeyPath, $agentKeyPath);
        chmod($agentKeyPath, 0600);

        $originalSocket = getenv('SSH_AUTH_SOCK');
        $originalPid = getenv('SSH_AGENT_PID');
        $agentStarted = false;

        try {
            $output = shell_exec('ssh-agent -s 2>&1');

            if (! is_string($output)
                || preg_match('/SSH_AUTH_SOCK=([^;]+);/', $output, $socket) !== 1
                || preg_match('/SSH_AGENT_PID=([0-9]+);/', $output, $pid) !== 1) {
                $this->fail('Unable to start an isolated SSH agent for integration testing.');
            }

            putenv("SSH_AUTH_SOCK={$socket[1]}");
            putenv("SSH_AGENT_PID={$pid[1]}");
            $agentStarted = true;
            exec('ssh-add ' . escapeshellarg($agentKeyPath) . ' 2>&1', $addOutput, $addStatus);

            if ($addStatus !== 0) {
                $this->fail('Unable to load the integration-test key into the isolated SSH agent: ' . implode("\n", $addOutput));
            }

            return $callback($socket[1]);
        } finally {
            if ($agentStarted) {
                exec('ssh-agent -k >/dev/null 2>&1');
            }

            $this->restoreEnvironmentVariable('SSH_AUTH_SOCK', $originalSocket);
            $this->restoreEnvironmentVariable('SSH_AGENT_PID', $originalPid);
            $filesystem->deleteDirectory($directory);
        }
    }

    /**
     * Connect to a fixture server through the primary server.
     */
    protected function sshOneHopConnection(string $host = 'ssh-server-b'): PendingConnection
    {
        $this->requireSshFixture();

        return $this->sshConnectionTo($host, 22)->withoutHostKeyVerification()
            ->through($this->sshConnection()->withoutHostKeyVerification());
    }

    /**
     * Connect to the third fixture server through the first two.
     */
    protected function sshTwoHopConnection(): PendingConnection
    {
        $bastion = $this->sshOneHopConnection();

        return $this->sshConnectionTo('ssh-server-c', 22)->withoutHostKeyVerification()->through($bastion);
    }

    /**
     * Determine whether the tests use the bundled SSH accounts.
     */
    protected function usesSshFixture(): bool
    {
        return env('SSH_TEST_USERNAME') === null;
    }

    /**
     * Skip tests that depend on the bundled SSH servers when using a custom identity.
     */
    protected function requireSshFixture(): void
    {
        if (! $this->usesSshFixture()) {
            $this->markTestSkipped('This test requires the SSH fixture. Unset SSH_TEST_USERNAME to use it.');
        }
    }

    /**
     * Connect with the second fixture identity.
     */
    protected function sshSecondTenantConnection(): PendingConnection
    {
        return $this->sshManager()->to($this->sshTestHost())->port($this->sshTestPort())
            ->as(self::SSH_SECOND_TENANT)
            ->usingKey((new Filesystem)->get(self::SSH_CLIENT_KEYS . 'ssh_test_b'));
    }

    /**
     * Get the sudo password for integration tests.
     */
    protected function sshTestSudoPassword(): string
    {
        return $this->usesSshFixture() ? $this->sshTestPassword() : (string) env('SSH_TEST_SUDO_PASSWORD', '');
    }

    /**
     * Get the SSH test host.
     */
    protected function sshTestHost(): string
    {
        return (string) env('SSH_TEST_HOST');
    }

    /**
     * Get the SSH test port.
     */
    protected function sshTestPort(): int
    {
        return (int) env('SSH_TEST_PORT', 22);
    }

    /**
     * Get the SSH test username.
     */
    protected function sshTestUsername(): string
    {
        return (string) env('SSH_TEST_USERNAME', 'ssh_test_a');
    }

    /**
     * Get the SSH test private key path.
     */
    protected function sshTestPrivateKeyPath(): string
    {
        return $this->usesSshFixture() ? self::SSH_CLIENT_KEYS . 'ssh_test_a' : (string) env('SSH_TEST_PRIVATE_KEY_PATH', '');
    }

    /**
     * Get the SSH test private key passphrase.
     */
    protected function sshTestPrivateKeyPassphrase(): ?string
    {
        $passphrase = (string) env('SSH_TEST_PRIVATE_KEY_PASSPHRASE', '');

        return $passphrase === '' ? null : $passphrase;
    }

    /**
     * Determine if a test password was configured.
     */
    protected function hasSshTestPassword(): bool
    {
        return $this->sshTestPassword() !== '';
    }

    /**
     * Get the SSH test password.
     */
    protected function sshTestPassword(): string
    {
        return $this->usesSshFixture() ? 'password-a' : (string) env('SSH_TEST_PASSWORD', '');
    }

    /**
     * Make a remote scratch directory path.
     */
    protected function makeSshRemoteDirectory(): string
    {
        $token = $this->app->make(ParallelTesting::class)->token();
        $worker = $token !== false ? $token : 'single';
        $test = preg_replace(
            '/[^A-Za-z0-9_-]+/',
            '-',
            basename(str_replace('\\', '/', static::class)) . '-' . $this->name(),
        );

        return "/tmp/hypervel-ssh-tests-{$worker}-" . getmypid()
            . "-{$test}-" . bin2hex(random_bytes(6));
    }

    /**
     * Get the SSH manager.
     */
    protected function sshManager(): SshManager
    {
        return $this->app->make(SshManager::class);
    }

    /**
     * Restore an environment variable to its original process value.
     */
    protected function restoreEnvironmentVariable(string $name, string|false $value): void
    {
        putenv($value === false ? $name : "{$name}={$value}");
    }
}
