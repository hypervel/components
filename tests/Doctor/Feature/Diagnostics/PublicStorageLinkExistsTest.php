<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Doctor\Diagnostics\PublicStorageLinkExists;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\File;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Doctor\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function file_put_contents;
use function is_link;
use function readlink;
use function symlink;
use function touch;

class PublicStorageLinkExistsTest extends TestCase
{
    use VerifiesDoubles;

    private string $basePath;

    /**
     * Create an isolated application directory.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = ParallelTesting::tempDir('DoctorPublicStorage');
        File::deleteDirectory($this->basePath);
        File::makeDirectory($this->basePath, 0775, true);
        $this->app->setBasePath($this->basePath);
    }

    /**
     * Remove temporary links and files.
     */
    protected function tearDown(): void
    {
        try {
            File::deleteDirectory($this->basePath);
        } finally {
            parent::tearDown();
        }
    }

    public function testReportsAMissingPublicStorageLinkAndCanFixIt(): void
    {
        $basePath = $this->basePath;
        mkdir($basePath . '/storage/app/public', 0775, true);
        mkdir($basePath . '/public', 0775, true);
        touch($basePath . '/storage/app/public/avatar.jpg');

        config(['filesystems.disks.public' => [
            'driver' => 'local',
            'root' => $basePath . '/storage/app/public',
        ], 'filesystems.links' => [$basePath . '/public/storage' => $basePath . '/storage/app/public']]);

        $diagnostic = $this->app->makeTransient(PublicStorageLinkExists::class);
        $result = $diagnostic->check();
        $fix = $diagnostic->fix(DiagnosticResult::fail('missing'));

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('Create the missing public storage links?', $result->confirmation);
        $this->assertSame('Create the public storage link with `php artisan storage:link`.', $result->remediation);
        $this->assertEquals([Link::docs('filesystem', 'the-public-disk')], $result->links);
        $this->assertSame('pass', $fix->status->value);
        $this->assertSame('pass', $diagnostic->check()->status->value);
    }

    public function testUsesTheConfiguredPublicPathWhenCheckingTheStorageLink(): void
    {
        $basePath = $this->basePath;
        $publicPath = $basePath . '/web';

        mkdir($basePath . '/storage/app/public', 0775, true);
        mkdir($publicPath, 0775, true);
        touch($basePath . '/storage/app/public/avatar.jpg');
        symlink($basePath . '/storage/app/public', $publicPath . '/storage');

        $this->app->usePublicPath($publicPath);
        config(['filesystems.disks.public' => [
            'driver' => 'local',
            'root' => $basePath . '/storage/app/public',
        ], 'filesystems.links' => [$publicPath . '/storage' => $basePath . '/storage/app/public']]);

        $result = $this->app->makeTransient(PublicStorageLinkExists::class)->check();

        $this->assertSame('pass', $result->status->value);
        $this->assertSame('The public storage link exists.', $result->summary);
    }

    #[DataProvider('placeholders')]
    public function testSkipsWhenPublicStorageOnlyContainsAPlaceholder(string $placeholder): void
    {
        $basePath = $this->basePath;
        mkdir($basePath . '/storage/app/public', 0775, true);
        mkdir($basePath . '/public', 0775, true);
        touch($basePath . '/storage/app/public/' . $placeholder);

        config(['filesystems.disks.public' => [
            'driver' => 'local',
            'root' => $basePath . '/storage/app/public',
        ], 'filesystems.links' => [$basePath . '/public/storage' => $basePath . '/storage/app/public']]);

        $result = $this->app->makeTransient(PublicStorageLinkExists::class)->check();

        $this->assertSame('skip', $result->status->value);
        $this->assertSame('The public storage directory does not contain public files.', $result->summary);
    }

    /**
     * Provide supported directory placeholders.
     */
    public static function placeholders(): array
    {
        return [['.gitignore'], ['.gitkeep']];
    }

    public function testRepairsConfiguredLinksForACustomRootAndAcceptsRelativeLinks(): void
    {
        $root = $this->basePath . '/assets';
        mkdir($root);
        touch($root . '/avatar.jpg');
        $existing = $this->basePath . '/existing';
        $missing = $this->basePath . '/uploads';
        symlink('assets', $existing);
        config([
            'filesystems.disks.public' => ['driver' => 'local', 'root' => $root],
            'filesystems.links' => [$existing => $root, $missing => $root, $this->basePath . '/unrelated' => '/unrelated'],
        ]);
        $diagnostic = $this->app->makeTransient(PublicStorageLinkExists::class);
        $result = $diagnostic->check();

        $this->assertTrue($result->fixable);
        $this->assertStringContainsString($missing, $result->details);
        $this->assertStringNotContainsString($existing, $result->details);
        $this->assertSame('pass', $diagnostic->fix($result)->status->value);
        $this->assertSame('pass', $diagnostic->check()->status->value);
        $this->assertSame('assets', readlink($existing));
        $this->assertFalse(is_link($this->basePath . '/unrelated'));
    }

    #[DataProvider('conflicts')]
    public function testPreservesConflictingPathsAndDoesNotOfferAMixedRepair(string $kind, string $code): void
    {
        $root = $this->basePath . '/assets';
        mkdir($root);
        touch($root . '/avatar.jpg');
        $link = $this->basePath . '/uploads';

        match ($kind) {
            'wrong' => symlink($this->basePath, $link),
            'dangling' => symlink($this->basePath . '/missing-target', $link),
            'file' => file_put_contents($link, 'keep'),
            'directory' => mkdir($link),
        };
        config([
            'filesystems.disks.public' => ['driver' => 'local', 'root' => $root],
            'filesystems.links' => [$link => $root, $this->basePath . '/missing' => $root],
        ]);

        $diagnostic = $this->app->makeTransient(PublicStorageLinkExists::class);
        $result = $diagnostic->check();

        $this->assertSame('public-storage-link-exists.' . $code, $result->code);
        $this->assertFalse($result->fixable);
        $this->assertSame('fail', $diagnostic->fix($result)->status->value);

        $this->assertFalse(is_link($this->basePath . '/missing'));

        match ($kind) {
            'wrong' => $this->assertSame($this->basePath, readlink($link)),
            'dangling' => $this->assertSame($this->basePath . '/missing-target', readlink($link)),
            'file' => $this->assertSame('keep', file_get_contents($link)),
            'directory' => $this->assertDirectoryExists($link),
        };
    }

    /**
     * Provide paths that require an explicit user decision.
     */
    public static function conflicts(): array
    {
        return [
            ['wrong', 'wrong-link'], ['dangling', 'wrong-link'],
            ['file', 'conflicting-path'], ['directory', 'conflicting-path'],
        ];
    }

    #[DataProvider('linkFailures')]
    public function testReportsWhenCreationDoesNotRepairTheLink(bool $success, ?string $exceptionClass): void
    {
        $root = $this->basePath . '/assets';
        mkdir($root);
        touch($root . '/avatar.jpg');
        config([
            'filesystems.disks.public' => ['driver' => 'local', 'root' => $root],
            'filesystems.links' => [$this->basePath . '/uploads' => $root],
        ]);
        $files = Double::for(Filesystem::class)->strict();
        $create = $files->expects('link')->with($root, $this->basePath . '/uploads');

        if ($exceptionClass !== null) {
            $exception = new $exceptionClass('The link could not be created.');
            $create->throws($exception);

            if ($exception instanceof CanceledException) {
                $this->expectExceptionObject($exception);
            }
        } else {
            $create->returns($success);
        }

        $diagnostic = $this->app->make(PublicStorageLinkExists::class, ['files' => $files]);

        $result = $diagnostic->fix($diagnostic->check());

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString(
            $exceptionClass === null ? $this->basePath . '/uploads' : 'The link could not be created.',
            $result->details,
        );
    }

    public static function linkFailures(): array
    {
        return [
            'success without link' => [true, null],
            'failure' => [false, null],
            'exception' => [false, RuntimeException::class],
            'cancellation' => [false, CanceledException::class],
        ];
    }

    #[DataProvider('disksWithoutLinks')]
    public function testSkipsDisksWithoutApplicableLocalLinks(array $disk, string $code): void
    {
        config(['filesystems.disks.public' => $disk, 'filesystems.links' => []]);

        $result = $this->app->makeTransient(PublicStorageLinkExists::class)->check();

        $this->assertSame('skip', $result->status->value);
        $this->assertSame('public-storage-link-exists.' . $code, $result->code);
    }

    /**
     * Provide disks that do not need local links.
     */
    public static function disksWithoutLinks(): array
    {
        return [
            [['driver' => 's3'], 'not-default-local-path'],
            [['driver' => 'local', 'root' => '/unused'], 'not-configured'],
        ];
    }
}
