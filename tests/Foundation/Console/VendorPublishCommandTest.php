<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\VendorPublishCommand;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Tester\CommandTester;

use function basename;
use function dirname;
use function file_put_contents;
use function glob;
use function sort;
use function symlink;

class VendorPublishCommandTest extends TestCase
{
    use VerifiesDoubles;

    private ProviderRegistrations $registrations;

    protected Filesystem $filesystem;

    protected string $sourceDir;

    protected string $destDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registrations = new ProviderRegistrations;
        $this->app->instance(ProviderRegistrations::class, $this->registrations);
        $this->filesystem = new Filesystem;
        $this->sourceDir = ParallelTesting::tempDir('VendorPublishCommandSource');
        $this->destDir = ParallelTesting::tempDir('VendorPublishCommandDestination');

        $this->filesystem->deleteDirectory($this->sourceDir);
        $this->filesystem->deleteDirectory($this->destDir);
        $this->filesystem->ensureDirectoryExists($this->sourceDir);
        $this->filesystem->ensureDirectoryExists($this->destDir);
    }

    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->sourceDir);
        $this->filesystem->deleteDirectory($this->destDir);

        parent::tearDown();
    }

    public function testPublishesFile(): void
    {
        $source = $this->sourceDir . '/config.php';
        $dest = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return [];');

        $this->registrations->publish(TestPublishProvider::class, [$source => $dest]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertExitCode(0);

        $this->assertFileExists($dest);
        $this->assertFileEquals($source, $dest);
    }

    #[DataProvider('blankFilters')]
    public function testABlankOrConflictingFilterPublishesNothing(array $options, string $message): void
    {
        $source = $this->sourceDir . '/config.php';
        $dest = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return [];');
        $this->registrations->publish(TestPublishProvider::class, [$source => $dest], 'test-config');

        $this->artisan('vendor:publish', $options + ['--force' => true])
            ->assertOutputContains($message)
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($dest);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function blankFilters(): iterable
    {
        yield 'bare tag' => [['--tag' => [null]], 'The --tag option requires a value.'];
        yield 'null tag from code' => [['--tag' => null], 'The --tag option requires a value.'];
        yield 'blank tag' => [['--tag' => ['']], 'The --tag option requires a value.'];
        yield 'blank final tag' => [['--tag' => ['test-config', ' ']], 'The --tag option requires a value.'];
        yield 'blank provider with tag' => [['--provider' => '', '--tag' => ['test-config']], 'The --provider option requires a value.'];
        yield 'blank provider' => [['--provider' => ''], 'The --provider option requires a value.'];
        yield 'null provider from code' => [['--provider' => null], 'The --provider option requires a value.'];
        yield 'all with a tag' => [['--all' => true, '--tag' => ['test-config']], 'The --all option cannot be combined with --provider or --tag.'];
        yield 'all with a provider' => [['--all' => true, '--provider' => TestPublishProvider::class], 'The --all option cannot be combined with --provider or --tag.'];
    }

    public function testATagNamedZeroIsAFilter(): void
    {
        $source = $this->sourceDir . '/config.php';
        $dest = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return [];');
        $otherSource = $this->sourceDir . '/other.php';
        $otherDest = $this->destDir . '/other.php';
        file_put_contents($otherSource, '<?php return ["other"];');
        $this->registrations->publish(TestPublishProvider::class, [$source => $dest], '0');
        $this->registrations->publish(TestPublishProvider::class, [$otherSource => $otherDest]);

        $this->artisan('vendor:publish', ['--tag' => ['0']])
            ->assertExitCode(0);

        $this->assertFileExists($dest);
        $this->assertFileDoesNotExist($otherDest);
    }

    public function testAPromptedTagKeepsEverythingAfterItsLabel(): void
    {
        $source = $this->sourceDir . '/config.php';
        $dest = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return [];');
        $otherSource = $this->sourceDir . '/other.php';
        $otherDest = $this->destDir . '/other.php';
        file_put_contents($otherSource, '<?php return ["other"];');
        $this->registrations->publish(TestPublishProvider::class, [$source => $dest], 'assets: admin');
        $this->registrations->publish(TestPublishProvider::class, [$otherSource => $otherDest], 'assets');

        $label = "Which provider or tag's files would you like to publish?";
        $choice = '<fg=gray>Tag:</> assets: admin';

        $this->artisan('vendor:publish', input: (new ConsoleInput)
            ->answer($label, 'assets: admin')
            ->choice($label, $choice, [$choice]))
            ->assertExitCode(0);

        $this->assertFileExists($dest);
        $this->assertFileDoesNotExist($otherDest);
    }

    public function testPublishedAndSkippedPathsRemoveOnlyTheLeadingApplicationDirectory(): void
    {
        $source = $this->sourceDir . '/nested' . $this->sourceDir . '/config.php';
        $destination = $this->destDir . '/nested' . $this->sourceDir . '/config.php';
        $this->filesystem->ensureDirectoryExists(dirname($source));
        $this->filesystem->put($source, '<?php return [];');
        $this->registrations->publish(TestPublishProvider::class, [$source => $destination]);
        $originalBasePath = $this->app->basePath();

        try {
            $this->app->setBasePath($this->sourceDir);
            $tester = $this->commandTester($this->filesystem);

            $this->assertSame(0, $tester->execute(['--provider' => TestPublishProvider::class]));
            $this->assertStringContainsString(
                'Copying file [nested' . $this->sourceDir . '/config.php] to [' . $destination . ']',
                $tester->getDisplay(),
            );

            $this->assertSame(0, $tester->execute(['--provider' => TestPublishProvider::class]));
            $this->assertStringContainsString('File [' . $destination . '] already exists', $tester->getDisplay());

            $this->filesystem->delete($destination);
            $this->assertSame(0, $tester->execute(['--provider' => TestPublishProvider::class, '--existing' => true]));
            $this->assertStringContainsString('File [' . $destination . '] does not exist', $tester->getDisplay());
        } finally {
            $this->app->setBasePath($originalBasePath);
        }
    }

    public function testPublishesDirectory(): void
    {
        $sourceSubDir = $this->sourceDir . '/views';
        mkdir($sourceSubDir, 0755, true);
        file_put_contents($sourceSubDir . '/index.blade.php', '<h1>Hello</h1>');
        file_put_contents($sourceSubDir . '/layout.blade.php', '<html></html>');

        $destSubDir = $this->destDir . '/views';

        $this->registrations->publish(TestPublishProvider::class, [$sourceSubDir => $destSubDir]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertExitCode(0);

        $this->assertFileExists($destSubDir . '/index.blade.php');
        $this->assertFileExists($destSubDir . '/layout.blade.php');
        $this->assertStringEqualsFile($destSubDir . '/index.blade.php', '<h1>Hello</h1>');
    }

    public function testSkipsExistingFileWithoutForce(): void
    {
        $source = $this->sourceDir . '/config.php';
        $dest = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return ["new"];');
        file_put_contents($dest, '<?php return ["old"];');

        $this->registrations->publish(TestPublishProvider::class, [$source => $dest]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertExitCode(0);

        $this->assertStringEqualsFile($dest, '<?php return ["old"];');
    }

    public function testSkippedFileUsesConfiguredPathWhenDestinationDisappears(): void
    {
        $source = $this->sourceDir . '/config.php';
        $destination = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return ["new"];');
        $this->registrations->publish(TestPublishProvider::class, [$source => $destination]);

        $files = Double::for(new Filesystem)->passthru();
        $files->expects('exists')->with($destination)->returns(true);
        $tester = $this->commandTester($files);

        $this->assertSame(0, $tester->execute(['--provider' => TestPublishProvider::class]));
        $this->assertStringContainsString($destination, $tester->getDisplay());
        $this->assertStringContainsString('SKIPPED', $tester->getDisplay());
        $this->assertFileDoesNotExist($destination);
    }

    public function testOverwritesExistingFileWithForce(): void
    {
        $source = $this->sourceDir . '/config.php';
        $dest = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return ["new"];');
        file_put_contents($dest, '<?php return ["old"];');

        $this->registrations->publish(TestPublishProvider::class, [$source => $dest]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class, '--force' => true])
            ->assertExitCode(0);

        $this->assertStringEqualsFile($dest, '<?php return ["new"];');
    }

    public function testExistingOptionOnlyOverwritesExistingFiles(): void
    {
        $source1 = $this->sourceDir . '/existing.php';
        $source2 = $this->sourceDir . '/new.php';
        $dest1 = $this->destDir . '/existing.php';
        $dest2 = $this->destDir . '/new.php';

        file_put_contents($source1, '<?php return ["updated"];');
        file_put_contents($source2, '<?php return ["brand-new"];');
        file_put_contents($dest1, '<?php return ["old"];');

        $this->registrations->publish(TestPublishProvider::class, [
            $source1 => $dest1,
            $source2 => $dest2,
        ]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class, '--existing' => true])
            ->assertExitCode(0);

        $this->assertStringEqualsFile($dest1, '<?php return ["updated"];');
        $this->assertFileDoesNotExist($dest2);
    }

    #[DataProvider('migrationRepublishTimes')]
    public function testSkipsPreviouslyPublishedMigration(string $republishedAt): void
    {
        CarbonImmutable::setTestNow('2026-01-01 00:00:00');

        $source = $this->sourceDir . '/2024_01_01_000000_create_users_table.php';
        $destination = $this->destDir . '/2024_01_01_000000_create_users_table.php';
        file_put_contents($source, '<?php // first');
        $this->registerMigrations([$source => $destination]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertSuccessful();

        $published = $this->publishedMigration('create_users_table.php');
        file_put_contents($source, '<?php // second');
        CarbonImmutable::setTestNow($republishedAt);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertOutputContains(basename($published))
            ->assertSuccessful();

        $this->assertSame([$published], $this->publishedMigrations('create_users_table.php'));
        $this->assertStringEqualsFile($published, '<?php // first');
    }

    /**
     * Return the command times used to exercise same- and later-second reruns.
     */
    public static function migrationRepublishTimes(): array
    {
        return [
            'same second' => ['2026-01-01 00:00:00'],
            'later time' => ['2026-02-01 00:00:00'],
        ];
    }

    public function testDirectoryPublicationOnlyAddsMissingMigrations(): void
    {
        CarbonImmutable::setTestNow('2026-01-01 00:00:00');

        $source = $this->sourceDir . '/migrations';
        $destination = $this->destDir . '/migrations';
        $this->filesystem->ensureDirectoryExists($source);
        file_put_contents($source . '/2024_01_01_000000_create_users_table.php', '<?php // users-v1');
        file_put_contents($source . '/2024_01_02_000000_create_posts_table.php', '<?php // posts-v1');
        $this->registerMigrations([$source => $destination]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertSuccessful();

        $publishedUsers = $this->publishedMigration('create_users_table.php', $destination);
        $publishedPosts = $this->publishedMigration('create_posts_table.php', $destination);
        $this->filesystem->delete($publishedPosts);
        file_put_contents($source . '/2024_01_01_000000_create_users_table.php', '<?php // users-v2');
        file_put_contents($source . '/2024_01_02_000000_create_posts_table.php', '<?php // posts-v2');
        CarbonImmutable::setTestNow('2026-02-01 00:00:00');

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertSuccessful();

        $this->assertSame([$publishedUsers], $this->publishedMigrations('create_users_table.php', $destination));
        $this->assertStringEqualsFile($publishedUsers, '<?php // users-v1');
        $this->assertStringEqualsFile(
            $this->publishedMigration('create_posts_table.php', $destination),
            '<?php // posts-v2',
        );
    }

    public function testDirectoryPublicationOnlyUpdatesMigrationBasenames(): void
    {
        CarbonImmutable::setTestNow('2026-01-01 00:00:00');

        $source = $this->sourceDir . '/migrations';
        $sourceDirectory = $source . '/2020_01_01_000000_nested';
        $destination = $this->destDir . '/migrations';
        $destinationDirectory = $destination . '/2020_01_01_000000_nested';
        $migration = $sourceDirectory . '/2024_01_01_000000_create_users_table.php';
        $this->filesystem->ensureDirectoryExists($sourceDirectory);
        file_put_contents($migration, '<?php // first');
        $this->registerMigrations([$source => $destination]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertSuccessful();

        $published = $this->publishedMigration('create_users_table.php', $destinationDirectory);
        $this->assertSame(
            $destinationDirectory . '/2026_01_01_000001_create_users_table.php',
            $published,
        );

        file_put_contents($migration, '<?php // second');
        CarbonImmutable::setTestNow('2026-02-01 00:00:00');

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertSuccessful();

        $this->assertSame(
            [$published],
            $this->publishedMigrations('create_users_table.php', $destinationDirectory),
        );
        $this->assertStringEqualsFile($published, '<?php // first');
    }

    #[DataProvider('migrationOverwriteOptions')]
    public function testOverwritesPreviouslyPublishedMigrationInPlace(array $options): void
    {
        CarbonImmutable::setTestNow('2026-01-01 00:00:00');

        $source = $this->sourceDir . '/2024_01_01_000000_create_users_table.php';
        $destination = $this->destDir . '/2024_01_01_000000_create_users_table.php';
        file_put_contents($source, '<?php // first');
        $this->registerMigrations([$source => $destination]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertSuccessful();

        $published = $this->publishedMigration('create_users_table.php');
        file_put_contents($source, '<?php // second');
        CarbonImmutable::setTestNow('2026-02-01 00:00:00');

        $this->artisan('vendor:publish', [
            '--provider' => TestPublishProvider::class,
            ...$options,
        ])->assertSuccessful();

        $this->assertSame([$published], $this->publishedMigrations('create_users_table.php'));
        $this->assertStringEqualsFile($published, '<?php // second');
    }

    /**
     * Return options that intentionally overwrite a published migration.
     */
    public static function migrationOverwriteOptions(): array
    {
        return [
            'force' => [['--force' => true]],
            'existing' => [['--existing' => true]],
        ];
    }

    public function testExistingOptionSkipsUnpublishedMigration(): void
    {
        $source = $this->sourceDir . '/2024_01_01_000000_create_users_table.php';
        $destination = $this->destDir . '/2024_01_01_000000_create_users_table.php';
        file_put_contents($source, '<?php // migration');
        $this->registerMigrations([$source => $destination]);

        $this->artisan('vendor:publish', [
            '--provider' => TestPublishProvider::class,
            '--existing' => true,
        ])->assertOutputContains('SKIPPED')->assertSuccessful();

        $this->assertSame([], $this->publishedMigrations('create_users_table.php'));
    }

    public function testRejectsMultiplePublishedMigrationsWithTheSameSuffix(): void
    {
        $source = $this->sourceDir . '/2024_01_01_000000_create_users_table.php';
        $destination = $this->destDir . '/2024_01_01_000000_create_users_table.php';
        $first = $this->destDir . '/2025_01_01_000000_create_users_table.php';
        $second = $this->destDir . '/2026_01_01_000000_create_users_table.php';
        file_put_contents($source, '<?php // migration');
        file_put_contents($first, '<?php // first');
        file_put_contents($second, '<?php // second');
        $this->registerMigrations([$source => $destination]);

        $tester = $this->commandTester($this->filesystem);

        try {
            $tester->execute(['--provider' => TestPublishProvider::class]);
            $this->fail('Expected duplicate published migrations to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('create_users_table.php', $exception->getMessage());
            $this->assertStringContainsString($first, $exception->getMessage());
            $this->assertStringContainsString($second, $exception->getMessage());
            $this->assertStringContainsString('Remove the duplicate migrations and retry', $exception->getMessage());
        }
    }

    public function testOnlyUpdatesRegisteredMigrationBasenames(): void
    {
        CarbonImmutable::setTestNow('2026-01-01 00:00:00');

        $source = $this->sourceDir . '/2024_01_01_000000_create_users_table.php';
        $parent = $this->destDir . '/2020_01_01_000000_migrations';
        $destination = $parent . '/2024_01_01_000000_create_users_table.php';
        file_put_contents($source, '<?php // migration');
        $this->filesystem->deleteDirectory($this->destDir);
        $this->registerMigrations([$source => $destination]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertSuccessful();

        $this->assertDirectoryExists($parent);
        $this->assertFileExists($parent . '/2026_01_01_000001_create_users_table.php');

        $unregistered = $this->sourceDir . '/2024_01_02_000000_create_posts_table.php';
        $unchanged = $parent . '/2024_01_02_000000_create_posts_table.php';
        symlink($source, $unregistered);
        $this->registrations->publish(TestPublishProvider::class, [$unregistered => $unchanged]);
        $other = $this->sourceDir . '/2025_01_02_000000_create_posts_table.php';
        file_put_contents($other, '<?php // other');
        $this->registerMigrations([$other => $parent . '/' . basename($other)]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertSuccessful();

        $this->assertFileEquals($source, $unchanged);
        $this->assertSame([$unchanged], $this->publishedMigrations('create_posts_table.php', $parent));
    }

    public function testPublishesByTag(): void
    {
        $source = $this->sourceDir . '/config.php';
        $dest = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return [];');

        $otherSource = $this->sourceDir . '/other.php';
        $otherDest = $this->destDir . '/other.php';
        file_put_contents($otherSource, '<?php return ["other"];');

        $this->registrations->publish(TestPublishProvider::class, [$source => $dest], 'test-config');
        $this->registrations->publish(TestPublishProvider::class, [$otherSource => $otherDest]);

        $this->artisan('vendor:publish', ['--tag' => ['test-config']])
            ->assertExitCode(0);

        $this->assertFileExists($dest);
        $this->assertFileDoesNotExist($otherDest);
    }

    public function testZeroTagDoesNotPublishUntaggedFiles(): void
    {
        $source = $this->sourceDir . '/config.php';
        $destination = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return [];');
        $this->registrations->publish(TestPublishProvider::class, [$source => $destination]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class, '--tag' => ['0']])
            ->assertSuccessful();

        $this->assertFileDoesNotExist($destination);
    }

    public function testPublishesByProvider(): void
    {
        $source = $this->sourceDir . '/config.php';
        $dest = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return [];');

        $otherSource = $this->sourceDir . '/other.php';
        $otherDest = $this->destDir . '/other.php';
        file_put_contents($otherSource, '<?php return ["other"];');

        $this->registrations->publish(TestPublishProvider::class, [$source => $dest]);
        $this->registrations->publish(OtherPublishProvider::class, [$otherSource => $otherDest]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertExitCode(0);

        $this->assertFileExists($dest);
        $this->assertFileDoesNotExist($otherDest);
    }

    public function testDirectoryPublicationRejectsLinksBeforeCopyingAnyFiles(): void
    {
        file_put_contents($this->sourceDir . '/first.txt', 'first');
        symlink($this->destDir, $this->sourceDir . '/linked');
        $this->registrations->publish(TestPublishProvider::class, [$this->sourceDir => $this->destDir]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertFailed()
            ->assertOutputContains('linked');

        $this->assertFileDoesNotExist($this->destDir . '/first.txt');
    }

    public function testExistingDoesNotCreateAnEmptyDestination(): void
    {
        $destination = $this->destDir . '/assets';
        file_put_contents($this->sourceDir . '/.hidden', 'contents');
        $this->registrations->publish(TestPublishProvider::class, [$this->sourceDir => $destination]);

        $this->artisan('vendor:publish', ['--existing' => true, '--all' => true])
            ->assertSuccessful()
            ->assertOutputContains('SKIPPED');
        $this->assertDirectoryDoesNotExist($destination);

        $this->artisan('vendor:publish', ['--all' => true])->assertSuccessful();
        $this->assertStringEqualsFile($destination . '/.hidden', 'contents');
    }

    public function testCreatesParentDirectories(): void
    {
        $source = $this->sourceDir . '/config.php';
        $dest = $this->destDir . '/nested/deep/config.php';
        file_put_contents($source, '<?php return [];');

        $this->registrations->publish(TestPublishProvider::class, [$source => $dest]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertExitCode(0);

        $this->assertFileExists($dest);
    }

    public function testPublishAllWithFlag(): void
    {
        $this->registrations->publish(TestPublishProvider::class, [$this->sourceDir . '/one.php' => $this->destDir . '/one.php']);
        $this->registrations->publish(OtherPublishProvider::class, [$this->sourceDir . '/two.php' => $this->destDir . '/two.php']);
        file_put_contents($this->sourceDir . '/one.php', '<?php return ["one"];');
        file_put_contents($this->sourceDir . '/two.php', '<?php return ["two"];');

        $this->artisan('vendor:publish', ['--all' => true])->assertSuccessful();

        $this->assertFileExists($this->destDir . '/one.php');
        $this->assertFileExists($this->destDir . '/two.php');
    }

    public function testKeepsMigrationDatesWhenDisabledInConfiguration(): void
    {
        config(['database.migrations.update_date_on_publish' => false]);

        $source = $this->sourceDir . '/2024_01_01_000000_create_users_table.php';
        $dest = $this->destDir . '/2024_01_01_000000_create_users_table.php';
        file_put_contents($source, '<?php // migration');

        (new TestPublishProvider($this->app))->publishMigrations([$source => $dest]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])->assertSuccessful();

        $this->assertFileExists($dest);
    }

    public function testMissingSourceFailsBeforeCopying(): void
    {
        $source = $this->sourceDir . '/config.php';
        file_put_contents($source, '<?php return [];');
        mkdir($this->sourceDir . '/empty');
        $this->registrations->publish(TestPublishProvider::class, [
            $source => $this->destDir . '/config.php',
            $this->sourceDir . '/empty' => $this->destDir . '/empty',
        ], 'config');
        $this->registrations->publish(TestPublishProvider::class, [
            $this->sourceDir . '/missing.php' => $this->destDir . '/missing.php',
        ], 'missing');

        $result = $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class]);

        $this->assertFileDoesNotExist($this->destDir . '/config.php');
        $result->assertFailed()->assertOutputContains('missing.php')->assertOutputMissing('SKIPPED');

        file_put_contents($this->destDir . '/config.php', 'edited');
        $this->artisan('vendor:publish', ['--tag' => ['config', 'missing'], '--force' => true])
            ->assertFailed()->assertOutputContains('missing.php')->assertOutputMissing('SKIPPED')->assertOutputMissing('Publishing');
        $this->assertSame('edited', file_get_contents($this->destDir . '/config.php'));
    }

    public function testCopyFailureDoesNotReportSuccess(): void
    {
        $source = $this->sourceDir . '/config.php';
        $destination = $this->destDir . '/config.php';
        file_put_contents($source, '<?php return [];');
        $this->registrations->publish(TestPublishProvider::class, [$source => $destination]);

        $files = Double::for(new Filesystem)->passthru();
        $files->expects('copy')->with($source, Argument::type('string'))->returns(false);
        $tester = $this->commandTester($files);

        try {
            $tester->execute(['--provider' => TestPublishProvider::class]);
            $this->fail('Expected vendor file copying to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame("Unable to copy [{$source}] to [{$destination}].", $exception->getMessage());
        }

        $this->assertFileDoesNotExist($destination);
        $this->assertStringNotContainsString('Copying file', $tester->getDisplay());
    }

    public function testEmptyDirectoryPublicationReportsConfiguredDestinationPath(): void
    {
        $source = $this->sourceDir . '/empty';
        $destination = $this->destDir . '/published-empty';
        $this->filesystem->ensureDirectoryExists($source);
        $this->registrations->publish(TestPublishProvider::class, [$source => $destination]);

        $this->artisan('vendor:publish', ['--provider' => TestPublishProvider::class])
            ->assertOutputContains('published-empty')
            ->assertSuccessful();
    }

    /**
     * Create a tester for the vendor publisher.
     */
    protected function commandTester(Filesystem $files): CommandTester
    {
        $command = new VendorPublishCommand($files, $this->registrations);
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);

        return new CommandTester($command);
    }

    /**
     * Register migration paths for the test provider.
     */
    protected function registerMigrations(array $paths): void
    {
        config(['database.migrations.update_date_on_publish' => true]);

        (new TestPublishProvider($this->app))->publishMigrations($paths);
    }

    /**
     * Return the published migration path for a suffix.
     */
    protected function publishedMigration(string $suffix, ?string $directory = null): string
    {
        $published = $this->publishedMigrations($suffix, $directory);

        $this->assertCount(1, $published);

        return $published[0];
    }

    /**
     * Return the published migration paths for a suffix.
     *
     * @return list<string>
     */
    protected function publishedMigrations(string $suffix, ?string $directory = null): array
    {
        $paths = glob(($directory ?? $this->destDir) . '/*_' . $suffix);

        $this->assertIsArray($paths);

        sort($paths, SORT_STRING);

        return $paths;
    }
}

class TestPublishProvider extends ServiceProvider
{
    /**
     * Register migration paths to publish.
     */
    public function publishMigrations(array $paths): void
    {
        $this->publishesMigrations($paths);
    }
}

class OtherPublishProvider extends ServiceProvider
{
}
