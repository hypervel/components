<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;

use function is_link;
use function readlink;
use function str_starts_with;
use function symlink;

class StorageCommandTest extends TestCase
{
    use VerifiesDoubles;

    protected Filesystem $files;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;

        $this->files->ensureDirectoryExists($this->app->publicPath());
        $this->files->ensureDirectoryExists($this->app->storagePath('app/public'));
    }

    protected function tearDown(): void
    {
        $linkPath = $this->app->publicPath('storage');

        if (is_link($linkPath)) {
            $this->files->delete($linkPath);
        }

        parent::tearDown();
    }

    public function testStorageLinkCreatesSymlink(): void
    {
        $this->artisan('storage:link')
            ->assertSuccessful()
            ->assertOutputContains('connected');

        $this->assertTrue(is_link($this->app->publicPath('storage')));
    }

    public function testStorageLinkAcceptsAnExistingCorrectLink(): void
    {
        $this->artisan('storage:link')->assertSuccessful();

        $this->artisan('storage:link')
            ->assertSuccessful()
            ->assertOutputContains('already exists');
    }

    public function testStorageLinkRecreatesWithForce(): void
    {
        $this->artisan('storage:link')->assertSuccessful();

        $this->artisan('storage:link', ['--force' => true])
            ->assertSuccessful()
            ->assertOutputContains('connected');

        $this->assertTrue(is_link($this->app->publicPath('storage')));
    }

    public function testStorageLinkCreatesRelativeSymlink(): void
    {
        $this->artisan('storage:link', ['--relative' => true])
            ->assertSuccessful()
            ->assertOutputContains('connected');

        $linkPath = $this->app->publicPath('storage');

        $this->assertTrue(is_link($linkPath));

        $target = readlink($linkPath);
        $this->assertFalse(str_starts_with($target, '/'), 'Expected a relative symlink target, got absolute: ' . $target);
    }

    public function testStorageLinkRecognizesBrokenSymlinkWithoutForce(): void
    {
        $link = $this->app->publicPath('storage');

        symlink($this->app->storagePath('missing'), $link);

        $this->artisan('storage:link')
            ->assertOutputContains('already exists')
            ->assertFailed();

        $this->assertTrue(is_link($link));
    }

    public function testRelativeLinkToUnmountedStorageIsAcceptedThroughAReleaseSymlink(): void
    {
        $release = $this->app->basePath('current');
        symlink($this->app->basePath(), $release);

        try {
            config(['filesystems.links' => [$this->app->publicPath('storage') => $release . '/storage/missing']]);
            symlink('../storage/missing', $this->app->publicPath('storage'));

            $this->artisan('storage:link')->assertSuccessful();
        } finally {
            unlink($release);
        }
    }

    public function testStorageLinkReportsAllBlockingPathsEvenWithForce(): void
    {
        $directory = $this->app->publicPath();
        $file = $this->app->basePath('composer.json');
        $target = $this->app->storagePath('app/public');
        config(['filesystems.links' => [$directory => $target, $file => $target]]);

        $this->artisan('storage:link', ['--force' => true])
            ->assertFailed()
            ->assertOutputContains('[public] already exists')
            ->assertOutputContains('[composer.json] already exists');
    }

    public function testStorageLinkReplacesBrokenSymlinkWithForce(): void
    {
        $link = $this->app->publicPath('storage');
        $target = $this->app->storagePath('app/public');

        symlink($this->app->storagePath('missing'), $link);

        $this->artisan('storage:link', ['--force' => true])
            ->assertOutputContains('connected')
            ->assertSuccessful();

        $this->assertTrue(is_link($link));
        $this->assertSame($target, readlink($link));
    }

    public function testStorageLinkFailsWhenForcedLinkRemovalLeavesTheLink(): void
    {
        $link = $this->app->publicPath('storage');
        $target = $this->app->storagePath('app/public');

        symlink($target, $link);

        $files = Double::for(Filesystem::class)->strict();
        $files->expects('delete')->with($link)->returns(false);
        $this->app->instance('files', $files);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("Unable to delete the existing link [{$link}].");

        (void) $this->artisan('storage:link', ['--force' => true]);
    }

    public function testStorageLinkAcceptsConcurrentDisappearanceDuringForcedRemoval(): void
    {
        $link = $this->app->publicPath('storage');
        $target = $this->app->storagePath('app/public');

        symlink($target, $link);

        $files = Double::for(new Filesystem)->passthru();
        $files->expects('delete')->with($link)->resolves(function () use ($link): bool {
            unlink($link);

            return false;
        });
        $this->app->instance('files', $files);

        $this->artisan('storage:link', ['--force' => true])
            ->assertOutputContains('connected')
            ->assertSuccessful();

        $this->assertTrue(is_link($link));
    }

    public function testStorageLinkFailsWhenNativeLinkCreationReturnsFalse(): void
    {
        $link = $this->app->publicPath('storage');
        $target = $this->app->storagePath('app/public');
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('link')->with($target, $link)->returns(false);
        $this->app->instance('files', $files);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("Unable to create a link from [{$link}] to [{$target}].");

        (void) $this->artisan('storage:link');
    }

    public function testStorageLinkAcceptsANullResultAfterAnOverrideCreatesTheLink(): void
    {
        $link = $this->app->publicPath('storage');
        $target = $this->app->storagePath('app/public');
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('link')
            ->with($target, $link)
            ->resolves(function () use ($target, $link): ?bool {
                symlink($target, $link);

                return null;
            });
        $this->app->instance('files', $files);

        $this->artisan('storage:link')
            ->assertOutputContains('connected')
            ->assertSuccessful();

        $this->assertTrue(is_link($link));
    }

    public function testStorageLinkFailsWhenCreationDoesNotEstablishTheLink(): void
    {
        $link = $this->app->publicPath('storage');
        $target = $this->app->storagePath('app/public');
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('link')->with($target, $link)->returns(true);
        $this->app->instance('files', $files);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("Unable to create a link from [{$link}] to [{$target}].");

        (void) $this->artisan('storage:link');
    }

    public function testStorageUnlinkRemovesSymlink(): void
    {
        $this->artisan('storage:link')->assertSuccessful();
        $this->assertTrue(is_link($this->app->publicPath('storage')));

        $this->artisan('storage:unlink')
            ->assertSuccessful()
            ->assertOutputContains('deleted');

        $this->assertFalse(is_link($this->app->publicPath('storage')));
    }

    public function testStorageUnlinkRemovesBrokenSymlink(): void
    {
        $link = $this->app->publicPath('storage');

        symlink($this->app->storagePath('missing'), $link);

        $this->artisan('storage:unlink')
            ->assertOutputContains('deleted')
            ->assertSuccessful();

        $this->assertFalse(is_link($link));
    }

    public function testStorageUnlinkFailsWhenLinkRemains(): void
    {
        $link = $this->app->publicPath('storage');

        symlink($this->app->storagePath('missing'), $link);

        $files = Double::for(Filesystem::class)->strict();
        $files->expects('delete')->with($link)->returns(false);
        $this->app->instance('files', $files);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("Unable to delete the link [{$link}].");

        (void) $this->artisan('storage:unlink');
    }

    public function testStorageUnlinkAcceptsConcurrentDisappearance(): void
    {
        $link = $this->app->publicPath('storage');

        symlink($this->app->storagePath('missing'), $link);

        $files = Double::for(Filesystem::class)->strict();
        $files->expects('delete')->with($link)->resolves(function () use ($link): bool {
            unlink($link);

            return false;
        });
        $this->app->instance('files', $files);

        $this->artisan('storage:unlink')
            ->assertOutputContains('deleted')
            ->assertSuccessful();

        $this->assertFalse(is_link($link));
    }

    public function testStorageUnlinkDoesNothingWhenNoLink(): void
    {
        $this->artisan('storage:unlink')
            ->assertSuccessful();
    }
}
