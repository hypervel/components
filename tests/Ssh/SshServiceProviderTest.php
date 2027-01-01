<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Contracts\Console\Kernel;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Ssh\Console\BenchmarkCommand;
use Hypervel\Ssh\Console\SoakCommand;
use Hypervel\Ssh\Contracts\Factory;
use Hypervel\Ssh\SshManager;
use Hypervel\Ssh\SshServiceProvider;
use Hypervel\Testbench\Attributes\WithConfig;

class SshServiceProviderTest extends TestCase
{
    /**
     * Assert the provider registers the SSH manager and aliases.
     */
    public function testProviderRegistersSshManagerAndAliases(): void
    {
        $manager = $this->app->make('ssh');

        $this->assertInstanceOf(SshManager::class, $manager);
        $this->assertSame($manager, $this->app->make(Factory::class));
        $this->assertSame($manager, $this->app->make(SshManager::class));
    }

    public function testDoctorOnlyChecksRedisForConfiguredSharedLimits(): void
    {
        config(['ssh.governance.redis_connection' => 'leases']);
        $this->assertContains('leases', $this->app->make(RedisConnections::class)->names());

        config(['ssh.governance.per_target_concurrency' => 0]);
        $this->assertNotContains('leases', $this->app->make(RedisConnections::class)->names());

        config(['ssh.governance.per_group_rate' => 5]);
        $this->assertContains('leases', $this->app->make(RedisConnections::class)->names());
    }

    /**
     * Assert the provider registers its commands with console applications.
     */
    public function testProviderRegistersCommandsWhenRunningInConsole(): void
    {
        $commands = $this->app->make(Kernel::class)->all();

        $this->assertInstanceOf(BenchmarkCommand::class, $commands['ssh:benchmark']);
        $this->assertInstanceOf(SoakCommand::class, $commands['ssh:soak']);
    }

    /**
     * Assert the provider skips console-only registration outside the console.
     */
    public function testProviderSkipsConsoleRegistrationOutsideTheConsole(): void
    {
        $this->app->setRunningInConsole(false);

        $provider = new InspectableSshServiceProvider($this->app);
        $provider->boot();

        $this->assertSame([], $provider->registeredCommands);
        $this->assertFalse($provider->published);
    }

    /**
     * Assert the public factory contract exposes worker-local cancellation.
     */
    public function testFactoryContractExposesLocalGroupCancellation(): void
    {
        $factory = $this->app->make(Factory::class);

        $this->expectNotToPerformAssertions();
        $factory->cancelLocalGroup('runbook:1');
    }

    /**
     * Assert the provider merges default SSH config.
     */
    public function testProviderMergesDefaultConfig(): void
    {
        $config = $this->app->make('config');

        $this->assertSame('swoole', $config->string('ssh.driver'));
        $this->assertSame(22, $config->integer('ssh.defaults.port'));
        $this->assertSame('accept-new', $config->string('ssh.host_key.policy'));
        $this->assertSame(262144, $config->integer('ssh.transfers.buffer_size'));
    }

    /**
     * Assert the provider preserves nested defaults around partial app overrides.
     */
    #[WithConfig('ssh.defaults.command_timeout', 17)]
    #[WithConfig('ssh.governance.per_target_concurrency', 3)]
    #[WithConfig('ssh.pools.default.max_connections', 5)]
    #[WithConfig('ssh.pools.tenant', ['max_connections' => 1])]
    #[WithConfig('ssh.rsync.timeout', 42)]
    public function testProviderRecursivelyMergesNestedConfig(): void
    {
        $config = $this->app->make('config');

        $this->assertSame(17, $config->integer('ssh.defaults.command_timeout'));
        $this->assertSame(22, $config->integer('ssh.defaults.port'));
        $this->assertSame(3, $config->integer('ssh.governance.per_target_concurrency'));
        $this->assertSame(50, $config->integer('ssh.governance.fanout_concurrency'));
        $this->assertSame(5, $config->integer('ssh.pools.default.max_connections'));
        $this->assertSame(10.0, $config->float('ssh.pools.default.auth_timeout'));
        $this->assertSame(['max_connections' => 1], $config->array('ssh.pools.tenant'));
        $this->assertSame(42, $config->integer('ssh.rsync.timeout'));
        $this->assertSame('rsync', $config->string('ssh.rsync.binary'));
    }
}

class InspectableSshServiceProvider extends SshServiceProvider
{
    /** @var array<int, class-string> */
    public array $registeredCommands = [];

    public bool $published = false;

    /**
     * Capture registered commands.
     */
    public function commands(array $commands): void
    {
        $this->registeredCommands = $commands;
    }

    /**
     * Capture published paths.
     */
    protected function publishes(array $paths, mixed $groups = null): void
    {
        $this->published = true;
    }
}
