<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Config\Repository;
use Hypervel\Console\Command;
use Hypervel\Context\CoroutineContext;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Console\Seeds\SeedCommand;
use Hypervel\Database\Console\Seeds\WithoutModelEvents;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Seeder;
use Hypervel\Events\Dispatcher;
use Hypervel\Events\NullDispatcher;
use Hypervel\Foundation\Application;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\Assert;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;

use function str_contains;
use function substr_count;

class SeedCommandTest extends TestCase
{
    use VerifiesDoubles;

    protected function setUp(): void
    {
        parent::setUp();

        RecordsRootSeeder::$instances = [];
    }

    public function testHandle(): void
    {
        $seeder = Double::for(Seeder::class)->strict();
        $seeder->expects('setContainer')->returns($seeder);
        $seeder->expects('setCommand')->returns($seeder);
        $seeder->expects('__invoke')->resolves(function (): void {
            Assert::assertSame(
                'sqlite',
                CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
                'Seed connection should be set in Context during seeder invocation',
            );
        });

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();

        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);
        $app->instance('DatabaseSeeder', $seeder);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);

        $command->run(
            new ArrayInput(['--force' => true, '--database' => 'sqlite']),
            new NullOutput,
        );

        $this->assertNull(
            CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
            'Context should be cleared after seeding completes',
        );
    }

    #[DataProvider('seederProgressProvider')]
    public function testReportsProgressForExplicitSeedersOnly(array $arguments, bool $reportsProgress): void
    {
        $seeder = new RecordsRootSeeder;
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);
        $app->instance('DatabaseSeeder', $seeder);
        $app->instance('Database\Seeders\DatabaseSeeder', $seeder);
        $app->instance(RecordsRootSeeder::class, $seeder);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);
        $output = new BufferedOutput;

        $this->assertSame(0, $command->run(
            new ArrayInput($arguments + ['--force' => true, '--database' => 'sqlite']),
            $output,
        ));

        $this->assertSame([$seeder], RecordsRootSeeder::$instances);
        $text = $output->fetch();

        if ($reportsProgress) {
            $this->assertSame(2, substr_count($text, RecordsRootSeeder::class));
            $this->assertStringContainsString('RUNNING', $text);
            $this->assertMatchesRegularExpression('/[0-9,]+ ms DONE/', $text);
        } else {
            $this->assertStringNotContainsString('RUNNING', $text);
            $this->assertStringNotContainsString('DONE', $text);
        }
    }

    /**
     * Provide default and explicitly requested root seeders.
     */
    public static function seederProgressProvider(): array
    {
        return [
            'default' => [[], false],
            'short default name' => [['--class' => 'DatabaseSeeder'], false],
            'qualified default name' => [['class' => 'Database\Seeders\DatabaseSeeder'], false],
            'explicit option' => [['--class' => RecordsRootSeeder::class], true],
            'explicit argument' => [['class' => RecordsRootSeeder::class], true],
        ];
    }

    #[DataProvider('moduleSeederProvider')]
    public function testSeedersAreResolvedInTheSelectedModule(array $arguments, string $class, bool $reportsProgress): void
    {
        $seeder = new RecordsRootSeeder;
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);
        $app->instance(ModuleRegistry::class, ModuleFixtures::registry(vendor: ['reports']));
        $app->instance($class, $seeder);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);
        $output = new BufferedOutput;

        $this->assertSame(0, $command->run(
            new ArrayInput($arguments + ['--force' => true, '--database' => 'sqlite']),
            $output,
        ));

        $this->assertSame([$seeder], RecordsRootSeeder::$instances);
        $this->assertSame($reportsProgress, str_contains($output->fetch(), 'RUNNING'));
    }

    /**
     * Provide module seeder requests, the class they resolve to and whether progress is reported for it.
     */
    public static function moduleSeederProvider(): array
    {
        $blog = 'Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Database\Seeders\\';

        return [
            'root seeder' => [['--module' => 'blog'], $blog . 'DatabaseSeeder', false],
            'qualified root seeder' => [['--module' => 'blog', 'class' => $blog . 'DatabaseSeeder'], $blog . 'DatabaseSeeder', false],
            'class without a namespace' => [['--module' => 'blog', '--class' => 'PostSeeder'], $blog . 'PostSeeder', true],
            'class with a namespace' => [['--module' => 'blog', '--class' => RecordsRootSeeder::class], RecordsRootSeeder::class, true],
            'vendor-installed module' => [
                ['--module' => 'reports'],
                'Hypervel\Tests\Foundation\Fixtures\Modules\Reports\Database\Seeders\DatabaseSeeder',
                false,
            ],
        ];
    }

    public function testRootSeederConstructorCanMassAssignModels(): void
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $command = new SeedCommand($resolver);
        $command->setHypervel($app);

        $command->run(new ArrayInput([
            '--force' => true,
            '--database' => 'sqlite',
            '--class' => MassAssigningRootSeeder::class,
        ]), new NullOutput);

        $this->assertSame('seeded', RecordsRootSeeder::$instances[0]->model->getAttribute('name'));
    }

    public function testFailedSeederResolutionDoesNotReportProgress(): void
    {
        $exception = new RuntimeException('Seeder resolution failed');
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->bind(RecordsRootSeeder::class, fn () => throw $exception);
        $command = new SeedCommand($resolver);
        $command->setHypervel($app);
        $output = new BufferedOutput;

        try {
            $command->run(new ArrayInput([
                '--force' => true,
                '--database' => 'sqlite',
                '--class' => RecordsRootSeeder::class,
            ]), $output);

            $this->fail('Expected seeder resolution to throw.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }

        $text = $output->fetch();
        $this->assertStringNotContainsString('RUNNING', $text);
        $this->assertStringNotContainsString('DONE', $text);
    }

    public function testFailedSeederRestoresPreviousDefaultConnection(): void
    {
        // Simulate a pre-existing Context override (e.g., from an outer
        // migrator run) — seeding should restore that exact value if the
        // seeder throws, not leak 'sqlite' or clear it entirely.
        CoroutineContext::set(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY, 'pgsql');

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();

        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);
        $app->instance(ThrowingSeeder::class, new ThrowingSeeder);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);
        $output = new BufferedOutput;

        try {
            $command->run(
                new ArrayInput([
                    '--force' => true,
                    '--database' => 'sqlite',
                    '--class' => ThrowingSeeder::class,
                ]),
                $output,
            );

            self::fail('Expected the seeder to throw.');
        } catch (RuntimeException $exception) {
            self::assertSame('Seeder failed', $exception->getMessage());
        }

        Assert::assertSame(
            'pgsql',
            CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
            'Context should be restored to the pre-seed value even on exception',
        );

        $text = $output->fetch();
        $this->assertStringContainsString('RUNNING', $text);
        $this->assertStringNotContainsString('DONE', $text);
    }

    public function testWithoutModelEvents(): void
    {
        $instance = new UserWithoutModelEventsSeeder;

        $seeder = Double::for($instance)->passthru();
        $seeder->expects('setContainer')->returns($seeder);
        $seeder->expects('setCommand')->returns($seeder);

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();

        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);
        $app->instance(UserWithoutModelEventsSeeder::class, $seeder);

        $dispatcher = new Dispatcher;
        Model::setEventDispatcher($dispatcher);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);

        $command->run(
            new ArrayInput([
                '--force' => true,
                '--database' => 'sqlite',
                '--class' => UserWithoutModelEventsSeeder::class,
            ]),
            new NullOutput,
        );

        Assert::assertSame($dispatcher, Model::getEventDispatcher());
    }

    public function testProhibitable(): void
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();

        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);

        SeedCommand::prohibit();

        $code = $command->run(new ArrayInput([]), new NullOutput);

        Assert::assertSame(Command::FAILURE, $code);
    }

    #[TestWith([['class' => '']])]
    #[TestWith([['--class' => '']])]
    #[TestWith([['--class' => null]])]
    public function testABlankSeederClassIsRejectedBeforeSeeding(array $input): void
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $command = new SeedCommand($resolver);
        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $command->setHypervel($app);

        $code = $command->run(new ArrayInput($input + ['--force' => true]), new NullOutput);

        Assert::assertSame(Command::FAILURE, $code);
    }

    public function testHandleWithoutDatabaseOptionUsesResolverDefault(): void
    {
        // Regression for the SeedCommand::getDatabase() change: when no
        // --database is given, SeedCommand should read the current default
        // from the resolver (which respects an active Context override)
        // rather than going straight to config. This lets an outer scope's
        // Context override flow through to db:seed correctly.
        $seeder = Double::for(Seeder::class)->strict();
        $seeder->expects('setContainer')->returns($seeder);
        $seeder->expects('setCommand')->returns($seeder);
        $seeder->expects('__invoke')->resolves(function (): void {
            Assert::assertSame(
                'tenant_reporting',
                CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
                'Seeder should run with the resolver-derived default in Context',
            );
        });

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->expects('getDefaultConnection')->returns('tenant_reporting');

        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);
        $app->instance('DatabaseSeeder', $seeder);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);

        $command->run(new ArrayInput(['--force' => true]), new NullOutput);
    }

    public function testHandlePreservesZeroDatabaseOption(): void
    {
        $seeder = Double::for(Seeder::class)->strict();
        $seeder->expects('setContainer')->returns($seeder);
        $seeder->expects('setCommand')->returns($seeder);
        $seeder->expects('__invoke')->resolves(function (): void {
            Assert::assertSame(
                '0',
                CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
            );
        });

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();

        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);
        $app->instance('DatabaseSeeder', $seeder);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);

        $command->run(
            new ArrayInput(['--force' => true, '--database' => '0']),
            new NullOutput,
        );
    }

    public function testHandleWithEmptyDatabaseOptionUsesResolverDefault(): void
    {
        $seeder = Double::for(Seeder::class)->strict();
        $seeder->expects('setContainer')->returns($seeder);
        $seeder->expects('setCommand')->returns($seeder);
        $seeder->expects('__invoke')->resolves(function (): void {
            Assert::assertSame(
                'tenant_reporting',
                CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY),
            );
        });

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->expects('getDefaultConnection')->returns('tenant_reporting');

        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);
        $app->instance('DatabaseSeeder', $seeder);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);

        $command->run(
            new ArrayInput(['--force' => true, '--database' => '']),
            new NullOutput,
        );
    }

    public function testHandleDoesNotMutateConfigDatabaseDefault(): void
    {
        // Regression: db:seed must use Context, not config mutation. config
        // ('database.default') should be untouched after a seed run.
        $seeder = Double::for(Seeder::class)->strict();
        $seeder->expects('setContainer')->returns($seeder);
        $seeder->expects('setCommand')->returns($seeder);
        $seeder->expects('__invoke');

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();

        $config = new Repository(['database' => ['default' => 'pgsql']]);

        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);
        $app->instance('DatabaseSeeder', $seeder);
        $app->instance('config', $config);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);

        $command->run(
            new ArrayInput(['--force' => true, '--database' => 'sqlite']),
            new NullOutput,
        );

        Assert::assertSame(
            'pgsql',
            $config->get('database.default'),
            'db:seed must not mutate config("database.default")',
        );
    }

    public function testHandleResolvesAFreshUnboundRootSeederForEachRun(): void
    {
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();

        $app = new Application(__DIR__);
        $app->instance('env', 'development');
        $app->instance(ConnectionResolverInterface::class, $resolver);

        $command = new SeedCommand($resolver);
        $command->setHypervel($app);

        $input = [
            '--force' => true,
            '--database' => 'sqlite',
            '--class' => RecordsRootSeeder::class,
        ];

        $command->run(new ArrayInput($input), new NullOutput);
        $command->run(new ArrayInput($input), new NullOutput);

        $this->assertCount(2, RecordsRootSeeder::$instances);
        $this->assertNotSame(
            RecordsRootSeeder::$instances[0],
            RecordsRootSeeder::$instances[1],
        );
    }
}

class UserWithoutModelEventsSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        Assert::assertInstanceOf(NullDispatcher::class, Model::getEventDispatcher());
        Assert::assertSame('sqlite', CoroutineContext::get(ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY));
    }
}

class ThrowingSeeder extends Seeder
{
    public function run(): never
    {
        throw new RuntimeException('Seeder failed');
    }
}

class RecordsRootSeeder extends Seeder
{
    /** @var list<self> */
    public static array $instances = [];

    public function run(): void
    {
        static::$instances[] = $this;
    }
}

class MassAssigningRootSeeder extends RecordsRootSeeder
{
    public Model $model;

    /**
     * Create a model while constructing the root seeder.
     */
    public function __construct()
    {
        $this->model = new class(['name' => 'seeded']) extends Model {};
    }
}
