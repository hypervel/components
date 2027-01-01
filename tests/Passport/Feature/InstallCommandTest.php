<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Feature;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Passport\Console\InstallCommand;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_column;
use function array_filter;
use function array_values;

class InstallCommandTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Supply the package configuration without invoking child installers.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('passport', require __DIR__ . '/../../../src/passport/config/passport.php');
    }

    #[TestWith(['files'])]
    #[TestWith(['database'])]
    public function testKeysAreCreatedAtTheCorrectStageForTheirStore(string $store): void
    {
        config(['passport.key_store' => $store]);
        $command = new RecordingPassportInstallCommand;
        $tester = $this->tester($command);
        $tester->setInputs(['yes', 'yes']);
        $tester->execute(['--length' => '2048', '--force' => true]);
        $tester->assertCommandIsSuccessful();

        $this->assertSame(
            $store === 'files'
                ? ['passport:keys', 'vendor:publish', 'vendor:publish', 'migrate', 'passport:client']
                : ['vendor:publish', 'vendor:publish', 'migrate', 'passport:keys', 'passport:client'],
            array_column($command->calls, 'command'),
        );
        $keys = array_values(array_filter($command->calls, static fn (array $call): bool => $call['command'] === 'passport:keys'));
        $this->assertSame(['--force' => true, '--length' => '2048'], $keys[0]['arguments']);
    }

    public function testSkippingDatabaseMigrationsExplainsHowToCreateKeysAfterwards(): void
    {
        config(['passport.key_store' => 'database']);
        $command = new RecordingPassportInstallCommand;
        $tester = $this->tester($command);
        $tester->setInputs(['no']);
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $this->assertSame(['vendor:publish', 'vendor:publish'], array_column($command->calls, 'command'));
        $this->assertStringContainsString('Run passport:keys after migrating', $tester->getDisplay());
        $this->assertStringContainsString('If you need personal access tokens, run passport:client --personal after migrating.', $tester->getDisplay());
    }

    #[TestWith(['files'])]
    #[TestWith(['database'])]
    public function testWithoutMigrationPromptPublishesWithoutMigratingOrCreatingClients(string $store): void
    {
        config(['passport.key_store' => $store]);
        $command = new RecordingPassportInstallCommand;
        $tester = $this->tester($command);
        $tester->execute(['--without-migration-prompt' => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        $this->assertSame(
            $store === 'files'
                ? ['passport:keys', 'vendor:publish', 'vendor:publish']
                : ['vendor:publish', 'vendor:publish'],
            array_column($command->calls, 'command'),
        );
        $this->assertStringNotContainsString('Would you like', $tester->getDisplay());
        $this->assertStringContainsString('If you need personal access tokens, run passport:client --personal after migrating.', $tester->getDisplay());

        if ($store === 'database') {
            $this->assertStringContainsString('Run passport:keys after migrating', $tester->getDisplay());
        }
    }

    public function testFailedPublicationStopsBeforeMigrations(): void
    {
        config(['passport.key_store' => 'database']);
        $command = new RecordingPassportInstallCommand;
        $command->statuses['vendor:publish'] = Command::FAILURE;
        $tester = $this->tester($command);
        $tester->setInputs(['yes', 'yes']);

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertSame(['vendor:publish'], array_column($command->calls, 'command'));
    }

    public function testFailedMigrationsStopDatabaseKeyAndClientInstallation(): void
    {
        config(['passport.key_store' => 'database']);
        $command = new RecordingPassportInstallCommand;
        $command->statuses['migrate'] = Command::FAILURE;
        $tester = $this->tester($command);
        $tester->setInputs(['yes', 'yes']);
        $status = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame(['vendor:publish', 'vendor:publish', 'migrate'], array_column($command->calls, 'command'));
    }

    #[TestWith(['files', ['passport:keys', 'vendor:publish', 'vendor:publish', 'migrate', 'passport:client']])]
    #[TestWith(['database', ['vendor:publish', 'vendor:publish', 'migrate', 'passport:keys', 'passport:client']])]
    public function testExistingSigningKeysDoNotStopInstallationRetries(string $store, array $expectedCalls): void
    {
        config(['passport.key_store' => $store]);
        $command = new RecordingPassportInstallCommand;
        $command->statuses['passport:keys'] = Command::FAILURE;
        $tester = $this->tester($command);
        $tester->setInputs(['yes', 'yes']);
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $this->assertSame($expectedCalls, array_column($command->calls, 'command'));
    }

    #[TestWith(['shared', 'tenant', 'files', ['passport:keys', 'vendor:publish', 'vendor:publish', 'migrate'], ['yes']])]
    #[TestWith(['shared', 'tenant', 'database', ['vendor:publish', 'vendor:publish', 'migrate', 'passport:keys'], ['yes']])]
    #[TestWith(['shared', 'shared', 'database', ['vendor:publish', 'vendor:publish', 'migrate', 'passport:keys', 'passport:client'], ['yes', 'yes']])]
    #[TestWith(['tenant', 'tenant', 'database', ['vendor:publish', 'vendor:publish', 'migrate'], ['yes']])]
    #[TestWith(['tenant', 'shared', 'database', ['vendor:publish', 'vendor:publish', 'migrate', 'passport:client'], ['yes', 'yes']])]
    public function testTenancyModesControlGlobalKeyAndPersonalClientInstallation(
        string $servers,
        string $clients,
        string $store,
        array $expectedCalls,
        array $inputs,
    ): void {
        $this->app->instance(TenancyManager::class, Double::for(TenancyManager::class)->strict());
        config([
            'passport.key_store' => $store,
            'passport.tenancy.servers' => $servers,
            'passport.tenancy.clients' => $clients,
        ]);

        $command = new RecordingPassportInstallCommand;
        $tester = $this->tester($command);
        $tester->setInputs($inputs);
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $this->assertSame($expectedCalls, array_column($command->calls, 'command'));

        if ($servers === 'tenant') {
            $this->assertStringContainsString('tenants:run --tenant=<key-or-slug> -- passport:keys', $tester->getDisplay());
        } else {
            $this->assertStringNotContainsString('-- passport:keys', $tester->getDisplay());
        }

        if ($clients === 'tenant') {
            $this->assertStringContainsString('tenants:run --tenant=<key-or-slug> -- passport:client --personal', $tester->getDisplay());
        } else {
            $this->assertStringNotContainsString('-- passport:client --personal', $tester->getDisplay());
        }
    }

    public function testWithoutMigrationPromptExplainsTenantCommandsWhenTenancyUsesTenantServersAndClients(): void
    {
        $this->app->instance(TenancyManager::class, Double::for(TenancyManager::class)->strict());
        config([
            'passport.key_store' => 'files',
            'passport.tenancy.servers' => 'tenant',
            'passport.tenancy.clients' => 'tenant',
        ]);

        $command = new RecordingPassportInstallCommand;
        $tester = $this->tester($command);
        $tester->execute(['--without-migration-prompt' => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();

        $this->assertSame(['vendor:publish', 'vendor:publish'], array_column($command->calls, 'command'));
        $this->assertStringContainsString('tenants:run --tenant=<key-or-slug> -- passport:keys', $tester->getDisplay());
        $this->assertStringContainsString('tenants:run --tenant=<key-or-slug> -- passport:client --personal', $tester->getDisplay());
    }

    /**
     * Run the real installer interaction while recording its child commands.
     */
    protected function tester(RecordingPassportInstallCommand $command): CommandTester
    {
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);

        return new CommandTester($command);
    }
}

class RecordingPassportInstallCommand extends InstallCommand
{
    /** @var list<array{command: string, arguments: array}> */
    public array $calls = [];

    /** @var array<string, int> */
    public array $statuses = [];

    /**
     * Record child commands without modifying the application's published files.
     */
    public function call(Command|string $command, array $arguments = []): int
    {
        $name = $command instanceof Command ? (string) $command->getName() : $command;
        $this->calls[] = ['command' => $name, 'arguments' => $arguments];

        return $this->statuses[$name] ?? Command::SUCCESS;
    }
}
