<?php

declare(strict_types=1);

namespace Hypervel\Tests\View;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\TestCase;
use Hypervel\View\FileViewFinder;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

use function realpath;
use function reset;

class ViewFileViewFinderTest extends TestCase
{
    use VerifiesDoubles;

    public function testBasicViewFinding(): void
    {
        $finder = $this->getFinder();
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.blade.php')->returns(true);

        $this->assertEquals(__DIR__ . '/foo.blade.php', $finder->find(view: 'foo'));
    }

    public function testCascadingFileLoading(): void
    {
        $finder = $this->getFinder();
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.blade.php')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.php')->returns(true);

        $this->assertEquals(__DIR__ . '/foo.php', $finder->find('foo'));
    }

    public function testDirectoryCascadingFileLoading(): void
    {
        $finder = $this->getFinder();
        $finder->addLocation(__DIR__ . '/nested');
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.blade.php')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.php')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.css')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.html')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/nested/foo.blade.php')->returns(true);

        $this->assertEquals(__DIR__ . '/nested/foo.blade.php', $finder->find('foo'));
    }

    public function testNamespacedBasicFileLoading(): void
    {
        $finder = $this->getFinder();
        $finder->addNamespace('foo', __DIR__ . '/foo');
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo/bar/baz.blade.php')->returns(true);

        $this->assertEquals(__DIR__ . '/foo/bar/baz.blade.php', $finder->find('foo::bar.baz'));
    }

    public function testCascadingNamespacedFileLoading(): void
    {
        $finder = $this->getFinder();
        $finder->addNamespace('foo', __DIR__ . '/foo');
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo/bar/baz.blade.php')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo/bar/baz.php')->returns(true);

        $this->assertEquals(__DIR__ . '/foo/bar/baz.php', $finder->find('foo::bar.baz'));
    }

    public function testDirectoryCascadingNamespacedFileLoading(): void
    {
        $finder = $this->getFinder();
        $finder->addNamespace('foo', [__DIR__ . '/foo', __DIR__ . '/bar']);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo/bar/baz.blade.php')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo/bar/baz.php')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo/bar/baz.css')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo/bar/baz.html')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/bar/bar/baz.blade.php')->returns(true);

        $this->assertEquals(__DIR__ . '/bar/bar/baz.blade.php', $finder->find('foo::bar.baz'));
    }

    public function testExceptionThrownWhenViewNotFound(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $finder = $this->getFinder();
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.blade.php')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.php')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.css')->returns(false);
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.html')->returns(false);

        $finder->find('foo');
    }

    public function testExceptionThrownOnInvalidViewName(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('No hint path defined for [name].'));

        $finder = $this->getFinder();
        $finder->find('name::');
    }

    public function testExceptionThrownWhenNoHintPathIsRegistered(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('No hint path defined for [name].'));

        $finder = $this->getFinder();
        $finder->find('name::foo');
    }

    public function testChangingPathPriorityReplacesWarmHits(): void
    {
        $root = __DIR__ . '/Fixtures';
        $finder = new FileViewFinder(new Filesystem, [$root]);
        $this->assertSame($root . '/basic.php', $finder->find('basic'));

        $finder->prependLocation($root . '/nested');
        $this->assertSame($root . '/nested/basic.php', $finder->find('basic'));

        $finder->setPaths([$root]);
        $this->assertSame($root . '/basic.php', $finder->find('basic'));
    }

    public function testNewNamespacesAndLowerPriorityPathsKeepWarmHits(): void
    {
        $finder = $this->getFinder();
        $path = __DIR__ . '/foo.blade.php';
        $finder->getFilesystem()->expects('exists')->with($path)->returns(true);
        $this->assertSame($path, $finder->find('foo'));

        $copy = clone $finder;
        $copy->replaceNamespace('mail', __DIR__ . '/Fixtures');
        $this->assertSame($path, $copy->find('foo'));

        $mail = __DIR__ . '/Fixtures/foo.blade.php';
        $copy->getFilesystem()->expects('exists')->with($mail)->returns(true);
        $this->assertSame($mail, $copy->find('mail::foo'));
        $copy->replaceNamespace('mail', __DIR__ . '/Fixtures');
        $copy->addNamespace('mail', __DIR__);
        $copy->addLocation(__DIR__ . '/Fixtures');
        $this->assertSame($mail, $copy->find('mail::foo'));
        $this->assertSame($path, $copy->find('foo'));
    }

    public function testNamespaceOverridesAreLocalToTheFinder(): void
    {
        $root = __DIR__ . '/Fixtures';
        $finder = new FileViewFinder(new Filesystem, []);
        $finder->addNamespace('mail', $root);
        $this->assertSame($root . '/basic.php', $finder->find('mail::basic'));

        $copy = clone $finder;
        $copy->replaceNamespace('mail', $root . '/nested');
        $this->assertSame($root . '/nested/basic.php', $copy->find('mail::basic'));
        $copy->prependNamespace('mail', $root . '/namespaced');
        $this->assertSame($root . '/namespaced/basic.php', $copy->find('mail::basic'));
        $this->assertSame($root . '/basic.php', $finder->find('mail::basic'));
    }

    public function testAddingExtensionPrependsNotAppends(): void
    {
        $finder = $this->getFinder();
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.blade.php')->returns(true);
        $this->assertSame(__DIR__ . '/foo.blade.php', $finder->find('foo'));

        $finder->addExtension('baz');
        $finder->getFilesystem()->expects('exists')->with(__DIR__ . '/foo.baz')->returns(true);
        $this->assertSame(__DIR__ . '/foo.baz', $finder->find('foo'));
        $extensions = $finder->getExtensions();
        $this->assertSame('baz', reset($extensions));
    }

    public function testAddingExtensionsReplacesOldOnes(): void
    {
        $finder = $this->getFinder();
        $finder->addExtension('baz');
        $finder->addExtension('baz');

        $this->assertCount(5, $finder->getExtensions());
    }

    public function testPassingViewWithHintReturnsTrue(): void
    {
        $finder = $this->getFinder();

        $this->assertTrue($finder->hasHintInformation('hint::foo.bar'));
    }

    public function testPassingViewWithoutHintReturnsFalse(): void
    {
        $finder = $this->getFinder();

        $this->assertFalse($finder->hasHintInformation('foo.bar'));
    }

    public function testPassingViewWithFalseHintReturnsFalse(): void
    {
        $finder = $this->getFinder();

        $this->assertFalse($finder->hasHintInformation('::foo.bar'));
    }

    #[DataProvider('pathsProvider')]
    public function testNormalizedPaths(string $originalPath, string $exceptedPath): void
    {
        $finder = $this->getFinder();
        $finder->prependLocation($originalPath);
        $normalizedPath = $finder->getPaths()[0];
        $this->assertSame($exceptedPath, $normalizedPath);
    }

    /**
     * Provide paths and their normalized forms.
     *
     * @return array<array{string, string}>
     */
    public static function pathsProvider(): array
    {
        return [
            ['incorrect_path', 'incorrect_path'],
        ];
    }

    public function testNormalizedNamespaceHints(): void
    {
        $finder = $this->getFinder();
        $finder->addNamespace('foo', __DIR__ . '/Fixtures/../Fixtures/nested');
        $finder->prependNamespace('foo', 'incorrect_path');
        $finder->replaceNamespace('bar', [__DIR__ . '/Fixtures/nested/../namespaced']);

        $this->assertSame(['incorrect_path', realpath(__DIR__ . '/Fixtures/nested')], $finder->getHints()['foo']);
        $this->assertSame([realpath(__DIR__ . '/Fixtures/namespaced')], $finder->getHints()['bar']);
    }

    /**
     * Create a view finder with a mocked filesystem.
     */
    protected function getFinder(): FileViewFinder
    {
        return new FileViewFinder(Double::for(Filesystem::class)->strict(), [__DIR__]);
    }
}
