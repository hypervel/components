<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\Migrations\MigrationCreator;
use Hypervel\Engine\Channel;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Date;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;

use function basename;
use function Hypervel\Coroutine\parallel;

class DatabaseMigrationCreatorTest extends TestCase
{
    use VerifiesDoubles;

    public function testBasicCreateMethodStoresMigrationFile(): void
    {
        $creator = $this->getCreator();

        $creator->expects($this->once())->method('getDatePrefix')->willReturn('foo');
        $creator->getFilesystem()->expects('exists')->with('stubs/migration.stub')->returns(false);
        $creator->getFilesystem()->expects('get')->with($creator->stubPath() . '/migration.stub')->returns('return new class');
        $creator->getFilesystem()->expects('ensureDirectoryExists')->with('foo');
        $creator->getFilesystem()->expects('replace')->with('foo/foo_create_bar.php', 'return new class');

        $creator->create('create_bar', 'foo');
    }

    public function testBasicCreateMethodCallsPostCreateHooks(): void
    {
        $table = 'baz';

        $creator = $this->getCreator();
        unset($_SERVER['__migration.creator.table'], $_SERVER['__migration.creator.path']);
        $creator->afterCreate(function (?string $table, string $path): void {
            $_SERVER['__migration.creator.table'] = $table;
            $_SERVER['__migration.creator.path'] = $path;
        });

        $creator->expects($this->once())->method('getDatePrefix')->willReturn('foo');
        $creator->getFilesystem()->expects('exists')->with('stubs/migration.update.stub')->returns(false);
        $creator->getFilesystem()->expects('get')->with($creator->stubPath() . '/migration.update.stub')->returns('return new class {{ table }}');
        $creator->getFilesystem()->expects('ensureDirectoryExists')->with('foo');
        $creator->getFilesystem()->expects('replace')->with('foo/foo_create_bar.php', 'return new class baz');

        $creator->create('create_bar', 'foo', $table);

        $this->assertSame($table, $_SERVER['__migration.creator.table']);
        $this->assertSame('foo/foo_create_bar.php', $_SERVER['__migration.creator.path']);

        unset($_SERVER['__migration.creator.table'], $_SERVER['__migration.creator.path']);
    }

    public function testTableUpdateMigrationStoresMigrationFile(): void
    {
        $creator = $this->getCreator();
        $creator->expects($this->once())->method('getDatePrefix')->willReturn('foo');
        $creator->getFilesystem()->expects('exists')->with('stubs/migration.update.stub')->returns(false);
        $creator->getFilesystem()->expects('get')->with($creator->stubPath() . '/migration.update.stub')->returns('return new class {{ table }}');
        $creator->getFilesystem()->expects('ensureDirectoryExists')->with('foo');
        $creator->getFilesystem()->expects('replace')->with('foo/foo_create_bar.php', 'return new class baz');

        $creator->create('create_bar', 'foo', 'baz');
    }

    public function testTableCreationMigrationStoresMigrationFile(): void
    {
        $creator = $this->getCreator();
        $creator->expects($this->once())->method('getDatePrefix')->willReturn('foo');
        $creator->getFilesystem()->expects('exists')->with('stubs/migration.create.stub')->returns(false);
        $creator->getFilesystem()->expects('get')->with($creator->stubPath() . '/migration.create.stub')->returns('return new class {{ table }}');
        $creator->getFilesystem()->expects('ensureDirectoryExists')->with('foo');
        $creator->getFilesystem()->expects('replace')->with('foo/foo_create_bar.php', 'return new class baz');

        $creator->create('create_bar', 'foo', 'baz', true);
    }

    public function testAnonymousMigrationIgnoresUnrelatedClassesAndDoesNotLoadOtherMigrations(): void
    {
        $files = new Filesystem;
        $path = ParallelTesting::tempDir('DatabaseMigrationCreatorTest-anonymous');
        $files->deleteDirectory($path);
        $files->ensureDirectoryExists($path);

        try {
            $files->put($path . '/existing.php', '<?php throw new RuntimeException("Unexpected migration load");');
            $migration = (new MigrationCreator($files))->create('date_time', $path);

            $this->assertStringContainsString('return new class', $files->get($migration));
        } finally {
            $files->deleteDirectory($path);
        }
    }

    public function testMigrationsCreatedWithinTheSameSecondHaveIncreasingDatePrefixes(): void
    {
        Date::setTestNow('2026-07-13 14:41:22');

        $files = new Filesystem;
        $path = ParallelTesting::tempDir('DatabaseMigrationCreatorTest-increasing-prefixes');
        $files->deleteDirectory($path);

        try {
            $creator = new MigrationCreator($files, $path . '/stubs');

            $first = $creator->create('create_bs_table', $path, 'bs', true);
            $second = $creator->create('create_as_table', $path, 'as', true);

            $this->assertSame($path . '/2026_07_13_144122_create_bs_table.php', $first);
            $this->assertSame($path . '/2026_07_13_144123_create_as_table.php', $second);
        } finally {
            $files->deleteDirectory($path);
        }
    }

    public function testOverriddenDatePrefixRetainsExistingBehavior(): void
    {
        $files = new Filesystem;
        $path = ParallelTesting::tempDir('DatabaseMigrationCreatorTest-overridden-prefix');
        $files->deleteDirectory($path);
        $creator = new class($files, $path . '/stubs') extends MigrationCreator {
            protected function getDatePrefix(string $path): string
            {
                return 'custom_prefix';
            }
        };

        try {
            $first = $creator->create('create_bs_table', $path, 'bs', true);
            $second = $creator->create('create_as_table', $path, 'as', true);

            $this->assertSame($path . '/custom_prefix_create_bs_table.php', $first);
            $this->assertSame($path . '/custom_prefix_create_as_table.php', $second);
        } finally {
            $files->deleteDirectory($path);
        }
    }

    public function testCustomStubIsPublishedAsTheFinalMigrationBeforeHooksRun(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('DatabaseMigrationCreatorTest-custom-stub');
        $migrationPath = $directory . '/migrations';
        $stubPath = $directory . '/package.stub';
        $stub = '<?php return new class {{ table }} {};';

        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);
        $filesystem->put($stubPath, $stub);
        Date::setTestNow('2026-07-23 12:00:00');

        try {
            $creator = new MigrationCreator($filesystem);
            $creator->afterCreate(function (?string $table, string $path) use ($filesystem): void {
                $this->assertSame('baz', $table);
                $this->assertSame('<?php return new class baz {};', $filesystem->get($path));

                $filesystem->append($path, "\n// Updated by hook.");
            });

            $path = $creator->create('create_bar', $migrationPath, 'baz', stubPath: $stubPath);

            $this->assertSame(
                "<?php return new class baz {};\n// Updated by hook.",
                $filesystem->get($path)
            );
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testCustomStubReadFailureDoesNotPublishAMigration(): void
    {
        $exception = new RuntimeException('Unable to read stub.');
        $creator = $this->getCreator([]);
        $creator->getFilesystem()->expects('get')->with('package.stub')->throws($exception);
        $creator->getFilesystem()->expects('ensureDirectoryExists')->never();
        $creator->getFilesystem()->expects('replace')->never();

        try {
            $creator->create('create_bar', 'foo', stubPath: 'package.stub');
            $this->fail('Expected the stub read to fail.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }
    }

    public function testPublicationFailureDoesNotFirePostCreateHooks(): void
    {
        $exception = new RuntimeException('Unable to publish migration.');
        $creator = $this->getCreator();
        $creator->expects($this->once())->method('getDatePrefix')->willReturn('foo');
        $creator->getFilesystem()->expects('get')->with('package.stub')->returns('return new class');
        $creator->getFilesystem()->expects('ensureDirectoryExists')->with('foo');
        $creator->getFilesystem()->expects('replace')->throws($exception);

        $hookCalled = false;
        $creator->afterCreate(function () use (&$hookCalled): void {
            $hookCalled = true;
        });

        try {
            $creator->create('create_bar', 'foo', stubPath: 'package.stub');
            $this->fail('Expected migration publication to fail.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }

        $this->assertFalse($hookCalled);
    }

    public function testCollisionFreePrefixesAreIsolatedAcrossConcurrentPaths(): void
    {
        $filesystem = new Filesystem;
        $directory = ParallelTesting::tempDir('DatabaseMigrationCreatorTest-collision-free');
        $firstPath = $directory . '/first';
        $secondPath = $directory . '/second';
        $stubPath = $directory . '/migration.stub';

        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($firstPath);
        $filesystem->ensureDirectoryExists($secondPath);
        $filesystem->put($stubPath, '<?php return new class {};');
        $filesystem->put($firstPath . '/2026_07_23_120000_existing.php', '<?php return new class {};');

        $entered = new Channel(1);
        $continue = new Channel(1);
        $creator = new BlockingMigrationCreator($filesystem, $entered, $continue);

        Date::setTestNow('2026-07-23 12:00:00');

        try {
            $paths = parallel([
                'first' => fn (): string => $creator->create('first', $firstPath, stubPath: $stubPath),
                'second' => function () use ($creator, $secondPath, $stubPath, $entered, $continue): string {
                    if ($entered->pop(5.0) !== true) {
                        throw new RuntimeException('The first migration did not reach the prefix barrier within five seconds.');
                    }

                    $path = $creator->create('second', $secondPath, stubPath: $stubPath);

                    if (! $continue->push(true, 5.0)) {
                        throw new RuntimeException('The first migration did not accept its release signal within five seconds.');
                    }

                    return $path;
                },
            ]);

            $this->assertSame('2026_07_23_120001_first.php', basename($paths['first']));
            $this->assertSame('2026_07_23_120000_second.php', basename($paths['second']));
        } finally {
            $filesystem->deleteDirectory($directory);
        }
    }

    /**
     * Get a migration creator with mocked filesystem access.
     */
    protected function getCreator(array $methods = ['getDatePrefix']): MigrationCreator
    {
        $files = Double::for(Filesystem::class)->strict();
        $customStubs = 'stubs';

        if ($methods === []) {
            return new MigrationCreator($files, $customStubs);
        }

        return $this->getMockBuilder(MigrationCreator::class)
            ->onlyMethods($methods)
            ->setConstructorArgs([$files, $customStubs])
            ->getMock();
    }
}

class BlockingMigrationCreator extends MigrationCreator
{
    protected int $datePrefixCalls = 0;

    public function __construct(
        Filesystem $files,
        protected Channel $entered,
        protected Channel $continue,
    ) {
        parent::__construct($files);
    }

    protected function getDatePrefix(string $path): string
    {
        if (++$this->datePrefixCalls === 1) {
            if (! $this->entered->push(true, 5.0)) {
                throw new RuntimeException('The second migration did not accept the prefix barrier within five seconds.');
            }

            if ($this->continue->pop(5.0) !== true) {
                throw new RuntimeException('The second migration did not release the first migration within five seconds.');
            }
        }

        return parent::getDatePrefix($path);
    }
}
