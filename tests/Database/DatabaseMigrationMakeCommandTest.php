<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\Console\Migrations\MigrateMakeCommand;
use Hypervel\Database\Migrations\MigrationCreator;
use Hypervel\Filesystem\FilesystemServiceProvider;
use Hypervel\Foundation\Application;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class DatabaseMigrationMakeCommandTest extends TestCase
{
    use VerifiesDoubles;

    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app = new Application(__DIR__);
        $this->app->useDatabasePath(__DIR__);
        $this->app->register(FilesystemServiceProvider::class);
    }

    public function testBasicCreateGivesCreatorProperArguments(): void
    {
        $creator = Double::for(MigrationCreator::class)->strict();
        $creator->expects('create')
            ->with('create_foo', __DIR__ . DIRECTORY_SEPARATOR . 'migrations', 'foo', true)
            ->returns(__DIR__ . '/Fixtures/migrations/2021_04_23_110457_create_foo.php');

        $this->runCommand($creator, ['name' => 'create_foo']);
    }

    public function testBasicCreateGivesCreatorProperArgumentsWhenNoTableCanBeGuessed(): void
    {
        $creator = Double::for(MigrationCreator::class)->strict();
        $creator->expects('create')
            ->with('update_foo', __DIR__ . DIRECTORY_SEPARATOR . 'migrations', null, false)
            ->returns(__DIR__ . '/Fixtures/migrations/2021_04_23_110457_create_foo.php');

        $this->runCommand($creator, ['name' => 'update_foo']);
    }

    public function testBasicCreateGivesCreatorProperArgumentsWhenNameIsStudlyCase(): void
    {
        $creator = Double::for(MigrationCreator::class)->strict();
        $creator->expects('create')
            ->with('create_foo', __DIR__ . DIRECTORY_SEPARATOR . 'migrations', 'foo', true)
            ->returns(__DIR__ . '/Fixtures/migrations/2021_04_23_110457_create_foo.php');

        $this->runCommand($creator, ['name' => 'CreateFoo']);
    }

    public function testBasicCreateGivesCreatorProperArgumentsWhenTableIsSet(): void
    {
        $creator = Double::for(MigrationCreator::class)->strict();
        $creator->expects('create')
            ->with('create_foo', __DIR__ . DIRECTORY_SEPARATOR . 'migrations', 'users', true)
            ->returns(__DIR__ . '/Fixtures/migrations/2021_04_23_110457_create_foo.php');

        $this->runCommand($creator, ['name' => 'create_foo', '--create' => 'users']);
    }

    public function testBasicCreateGivesCreatorProperArgumentsWhenCreateTablePatternIsFound(): void
    {
        $creator = Double::for(MigrationCreator::class)->strict();
        $creator->expects('create')
            ->with('create_users_table', __DIR__ . DIRECTORY_SEPARATOR . 'migrations', 'users', true)
            ->returns(__DIR__ . '/Fixtures/migrations/2021_04_23_110457_create_users_table.php');

        $this->runCommand($creator, ['name' => 'create_users_table']);
    }

    public function testCanSpecifyPathToCreateMigrationsIn(): void
    {
        $this->app->setBasePath('/home/hypervel');
        $creator = Double::for(MigrationCreator::class)->strict();
        $creator->expects('create')
            ->with('create_foo', '/home/hypervel/vendor/hypervel-package/migrations', 'users', true)
            ->returns('/home/hypervel/vendor/hypervel-package/migrations/2021_04_23_110457_create_foo.php');
        $this->runCommand($creator, ['name' => 'create_foo', '--path' => 'vendor/hypervel-package/migrations', '--create' => 'users']);
    }

    #[TestWith(['--path', ''])]
    #[TestWith(['--path', null])]
    #[TestWith(['--table', ''])]
    #[TestWith(['--create', ''])]
    #[TestWith(['--module', null])]
    public function testABlankOptionCreatesNoMigration(string $option, ?string $value): void
    {
        $creator = Double::for(MigrationCreator::class)->strict();
        $creator->expects('create')->never();
        $this->runCommand($creator, ['name' => 'create_foo', $option => $value], 1);
    }

    public function testMigrationIsCreatedInTheSelectedModule(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry());
        $creator = Double::for(MigrationCreator::class)->strict();
        $creator->expects('create')
            ->with('create_foo', ModuleFixtures::path('blog', 'database/migrations'), 'foo', true)
            ->returns(ModuleFixtures::path('blog', 'database/migrations/2021_04_23_110457_create_foo.php'));

        $this->runCommand($creator, ['name' => 'create_foo', '--module' => 'blog']);
    }

    public function testMigrationIsNotCreatedInAVendorInstalledModule(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(vendor: ['reports']));
        $creator = Double::for(MigrationCreator::class)->strict();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Module [reports] is installed as a vendor package. This command only works with the application's own modules.");

        $this->runCommand($creator, ['name' => 'create_foo', '--module' => 'reports']);
    }

    private function runCommand(MigrationCreator $creator, array $input, int $expectedStatus = 0): void
    {
        $command = new MigrateMakeCommand($creator);
        $command->setHypervel($this->app);

        $this->assertSame($expectedStatus, $command->run(new ArrayInput($input), new NullOutput));
    }
}
