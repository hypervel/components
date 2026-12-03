<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ssh\Concerns;

use Closure;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\SshManager;
use Hypervel\Testing\ParallelTesting;
use Throwable;

trait InteractsWithSshServer
{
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

        if ($this->sshTestUsername() === '') {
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

        if ($this->hasSshTestPrivateKey()) {
            $privateKey = file_get_contents($this->sshTestPrivateKeyPath());

            if ($privateKey === false) {
                $this->fail('Unable to read SSH_TEST_PRIVATE_KEY_PATH.');
            }

            return $connection->usingKey($privateKey, passphrase: $this->sshTestPrivateKeyPassphrase());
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
     * Run a callback with an isolated agent loaded from the committed test key.
     */
    protected function withSshAgent(Closure $callback): mixed
    {
        if (trim((string) shell_exec('command -v ssh-agent 2>/dev/null')) === ''
            || trim((string) shell_exec('command -v ssh-add 2>/dev/null')) === '') {
            $this->markTestSkipped('Install ssh-agent and ssh-add to run agent SSH integration tests.');
        }

        $privateKeyPath = $this->sshTestPrivateKeyPath();
        if ($privateKeyPath === '' || ! is_file($privateKeyPath)) {
            $this->markTestSkipped('Set SSH_TEST_PRIVATE_KEY_PATH to run agent SSH integration tests.');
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
     * Create a one-hop connection through the configured topology bastion.
     */
    protected function sshOneHopConnection(): PendingConnection
    {
        $this->requireSshTopology();

        return $this->sshTopologyNode(
            $this->sshTopologyTargetHost(),
            $this->sshTopologyTargetPort(),
        )->through($this->sshTopologyBastion());
    }

    /**
     * Create a two-hop connection through both configured topology servers.
     */
    protected function sshTwoHopConnection(): PendingConnection
    {
        $this->requireSshTopology(requireFinalHost: true);

        $innerBastion = $this->sshTopologyNode(
            $this->sshTopologyTargetHost(),
            $this->sshTopologyTargetPort(),
        )->through($this->sshTopologyBastion());

        return $this->sshTopologyNode(
            $this->sshTopologyFinalHost(),
            $this->sshTopologyFinalPort(),
        )->through($innerBastion);
    }

    /**
     * Create the externally reachable topology bastion.
     */
    protected function sshTopologyBastion(): PendingConnection
    {
        return $this->sshTopologyNode(
            (string) env('SSH_TEST_TOPOLOGY_BASTION_HOST'),
            (int) env('SSH_TEST_TOPOLOGY_BASTION_PORT', 2222),
        );
    }

    /**
     * Create one topology node with the shared test identity.
     */
    protected function sshTopologyNode(string $host, int $port): PendingConnection
    {
        return $this->sshManager()
            ->to($host)
            ->port($port)
            ->as((string) env('SSH_TEST_TOPOLOGY_USERNAME'))
            ->usingPassword((string) env('SSH_TEST_TOPOLOGY_PASSWORD'))
            ->withoutHostKeyVerification();
    }

    /**
     * Require the optional in-repo multi-server SSH topology.
     */
    protected function requireSshTopology(bool $requireFinalHost = false): void
    {
        $required = [
            'SSH_TEST_TOPOLOGY_BASTION_HOST',
            'SSH_TEST_TOPOLOGY_TARGET_HOST',
            'SSH_TEST_TOPOLOGY_USERNAME',
            'SSH_TEST_TOPOLOGY_PASSWORD',
        ];

        if ($requireFinalHost) {
            $required[] = 'SSH_TEST_TOPOLOGY_FINAL_HOST';
        }

        foreach ($required as $name) {
            if ((string) env($name, '') === '') {
                $this->markTestSkipped('Configure the SSH_TEST_TOPOLOGY_* values to run bastion topology integration tests.');
            }
        }
    }

    /**
     * Get the topology target host resolved by the outer bastion.
     */
    protected function sshTopologyTargetHost(): string
    {
        return (string) env('SSH_TEST_TOPOLOGY_TARGET_HOST');
    }

    /**
     * Get the topology target SSH port.
     */
    protected function sshTopologyTargetPort(): int
    {
        return (int) env('SSH_TEST_TOPOLOGY_TARGET_PORT', 22);
    }

    /**
     * Get the final host resolved by the inner bastion.
     */
    protected function sshTopologyFinalHost(): string
    {
        return (string) env('SSH_TEST_TOPOLOGY_FINAL_HOST');
    }

    /**
     * Get the final topology SSH port.
     */
    protected function sshTopologyFinalPort(): int
    {
        return (int) env('SSH_TEST_TOPOLOGY_FINAL_PORT', 22);
    }

    /**
     * Create an SSH pending connection using the second tenant identity.
     */
    protected function sshSecondTenantConnection(): PendingConnection
    {
        if ($this->sshSecondTenantUsername() === '') {
            $this->markTestSkipped('Set SSH_TEST_TENANT_B_USERNAME to run second-tenant SSH integration tests.');
        }

        $connection = $this->sshManager()
            ->to($this->sshTestHost())
            ->port($this->sshTestPort())
            ->as($this->sshSecondTenantUsername());

        if ($this->sshSecondTenantPrivateKeyPath() !== '' && is_file($this->sshSecondTenantPrivateKeyPath())) {
            $privateKey = file_get_contents($this->sshSecondTenantPrivateKeyPath());

            if ($privateKey === false) {
                $this->fail('Unable to read SSH_TEST_TENANT_B_PRIVATE_KEY_PATH.');
            }

            return $connection->usingKey($privateKey, passphrase: $this->sshSecondTenantPrivateKeyPassphrase());
        }

        if ($this->sshSecondTenantPassword() !== '') {
            return $connection->usingPassword($this->sshSecondTenantPassword());
        }

        $this->markTestSkipped('Set SSH_TEST_TENANT_B_PRIVATE_KEY_PATH or SSH_TEST_TENANT_B_PASSWORD to run second-tenant SSH integration tests.');
    }

    /**
     * Get the sudo password for integration tests.
     */
    protected function sshTestSudoPassword(): string
    {
        return (string) env('SSH_TEST_SUDO_PASSWORD', '');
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
        return (string) env('SSH_TEST_USERNAME', '');
    }

    /**
     * Get the second tenant SSH username.
     */
    protected function sshSecondTenantUsername(): string
    {
        return (string) env('SSH_TEST_TENANT_B_USERNAME', '');
    }

    /**
     * Determine if a test private key was configured.
     */
    protected function hasSshTestPrivateKey(): bool
    {
        $path = $this->sshTestPrivateKeyPath();

        return $path !== '' && is_file($path);
    }

    /**
     * Get the SSH test private key path.
     */
    protected function sshTestPrivateKeyPath(): string
    {
        return (string) env('SSH_TEST_PRIVATE_KEY_PATH', '');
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
     * Get the second tenant private key path.
     */
    protected function sshSecondTenantPrivateKeyPath(): string
    {
        return (string) env('SSH_TEST_TENANT_B_PRIVATE_KEY_PATH', '');
    }

    /**
     * Get the second tenant private key passphrase.
     */
    protected function sshSecondTenantPrivateKeyPassphrase(): ?string
    {
        $passphrase = (string) env('SSH_TEST_TENANT_B_PRIVATE_KEY_PASSPHRASE', '');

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
        return (string) env('SSH_TEST_PASSWORD', '');
    }

    /**
     * Get the second tenant password.
     */
    protected function sshSecondTenantPassword(): string
    {
        return (string) env('SSH_TEST_TENANT_B_PASSWORD', '');
    }

    /**
     * Make a remote scratch directory path.
     */
    protected function makeSshRemoteDirectory(): string
    {
        $baseDirectory = rtrim((string) env('SSH_TEST_REMOTE_DIR', '/tmp'), '/');
        $token = $this->app->make(ParallelTesting::class)->token();
        $worker = $token !== false ? $token : 'single';
        $test = preg_replace(
            '/[^A-Za-z0-9_-]+/',
            '-',
            basename(str_replace('\\', '/', static::class)) . '-' . $this->name(),
        );

        return "{$baseDirectory}/hypervel-ssh-tests-{$worker}-" . getmypid()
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
