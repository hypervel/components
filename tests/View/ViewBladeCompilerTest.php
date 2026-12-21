<?php

declare(strict_types=1);

namespace Hypervel\Tests\View;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Engine\Channel;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\Compilers\Compiler;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use ReflectionProperty;
use RuntimeException;

use function clearstatcache;
use function hash;
use function Hypervel\Coroutine\parallel;
use function strlen;
use function substr;
use function time;
use function touch;
use function usleep;

class ViewBladeCompilerTest extends TestCase
{
    use VerifiesDoubles;

    public function testIsExpiredReturnsTrueIfCompiledFileDoesntExist(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(false);
        $this->assertTrue($compiler->isExpired('foo'));
    }

    public function testCannotConstructWithBadCachePath(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Please provide a valid cache path.'));

        new BladeCompiler($this->getFiles(), '');
    }

    public function testIsExpiredReturnsTrueWhenModificationTimesWarrant(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(true);
        $files->expects('lastModified')->with('foo')->returns(100);
        $files->expects('lastModified')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(0);
        $this->assertTrue($compiler->isExpired('foo'));
    }

    public function testIsExpiredReturnsTrueWhenSourceFileDoesntExist(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $compiled = __DIR__ . '/' . hash('xxh128', 'v3foo') . '.php';
        $files->expects('exists')->with($compiled)->returns(true);
        $files->expects('lastModified')->with('foo')->returns(false);

        $this->assertTrue($compiler->isExpired('foo'));
    }

    public function testIsExpiredReturnsTrueWhenCompiledFileDisappearsBeforeTimestampRead(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $compiled = __DIR__ . '/' . hash('xxh128', 'v3foo') . '.php';
        $files->expects('exists')->with($compiled)->returns(true);
        $files->expects('lastModified')->with('foo')->returns(100);
        $files->expects('lastModified')->with($compiled)->returns(false);

        $this->assertTrue($compiler->isExpired('foo'));
    }

    public function testIsExpiredReturnsTrueWhenModificationTimesAreEqual(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $compiled = __DIR__ . '/' . hash('xxh128', 'v3foo') . '.php';
        $files->expects('exists')->with($compiled)->returns(true);
        $files->expects('lastModified')->with('foo')->returns(100);
        $files->expects('lastModified')->with($compiled)->returns(100);

        $this->assertTrue($compiler->isExpired('foo'));
    }

    public function testIsExpiredReturnsFalseWhenUseCacheIsTrueAndNoFileModification(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(true);
        $files->expects('lastModified')->with('foo')->returns(0);
        $files->expects('lastModified')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(100);
        $this->assertFalse($compiler->isExpired('foo'));
    }

    public function testIsExpiredReturnsTrueWhenUseCacheIsFalse(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__, shouldCache: false);
        $this->assertTrue($compiler->isExpired('foo'));
    }

    public function testIsExpiredReturnsFalseWhenIgnoreCacheTimestampsIsTrue(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__, shouldCheckTimestamps: false);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(true);
        $this->assertFalse($compiler->isExpired('foo'));
    }

    public function testCompilePathIsProperlyCreated(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $this->assertEquals(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php', $compiler->getCompiledPath('foo'));
    }

    public function testGeneratedViewPathsRemainCorrectWhenThePathCacheIsFull(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $paths = new ReflectionProperty(Compiler::class, 'compiledPaths');
        for ($i = 0; $i < 5000; ++$i) {
            $compiler->getCompiledPath("view-{$i}");
        }

        $before = $paths->getValue($compiler);
        $this->assertArrayHasKey('view-0', $before);
        $this->assertSame(__DIR__ . '/' . hash('xxh128', 'v3extra') . '.php', $compiler->getCompiledPath('extra'));
        $this->assertSame($before, $paths->getValue($compiler));
    }

    public function testRelativeCompiledPathsPreserveExternalViewIdentity(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__, '/app');
        $relocated = new BladeCompiler($this->getFiles(), __DIR__, '/another/app/');
        $internal = $compiler->getCompiledPath('/app/views/page.blade.php');

        $this->assertSame($internal, $relocated->getCompiledPath('/another/app/views/page.blade.php'));
        $this->assertNotSame($internal, $compiler->getCompiledPath('/shared/app/views/page.blade.php'));
        $this->assertNotSame($internal, $compiler->getCompiledPath('/views/page.blade.php'));
        $this->assertNotSame($internal, $compiler->getCompiledPath('views/page.blade.php'));
    }

    public function testCompileCompilesFileAndReturnsContents(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('foo')->returns('Hello World');
        $files->expects('exists')->with(__DIR__)->returns(true);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(false);
        $files->expects('replace')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php', 'Hello World<?php /**PATH foo ENDPATH**/ ?>');
        $compiler->compile('foo');
    }

    public function testCompileMissingSourceThrowsPreciseFilesystemException(): void
    {
        $source = ParallelTesting::tempDir('ViewBladeCompilerMissingSource') . '/missing.blade.php';
        $compiler = new BladeCompiler(new Filesystem, __DIR__);

        $this->expectException(FileNotFoundException::class);
        $this->expectExceptionMessageIs("File does not exist at path {$source}.");

        $compiler->compile($source);
    }

    public function testCompileCompilesFileAndReturnsContentsCreatingDirectory(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('foo')->returns('Hello World');
        $files->expects('exists')->with(__DIR__)->returns(false);
        $files->expects('makeDirectory')->with(__DIR__, 0777, true, true);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(false);
        $files->expects('replace')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php', 'Hello World<?php /**PATH foo ENDPATH**/ ?>');
        $compiler->compile('foo');
    }

    public function testCompileUpdatesCacheIfChanged(): void
    {
        $compiledPath = __DIR__ . '/' . hash('xxh128', 'v3foo') . '.php';
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('foo')->returns('Hello World');
        $files->expects('exists')->with(__DIR__)->returns(true);
        $files->expects('exists')->with($compiledPath)->returns(true);
        $files->expects('hash')->with($compiledPath, 'xxh128')->returns(hash('xxh128', 'outdated content'));
        $files->expects('replace')->with($compiledPath, 'Hello World<?php /**PATH foo ENDPATH**/ ?>');
        $compiler->compile('foo');
    }

    public function testCompileKeepsCacheIfUnchanged(): void
    {
        $compiledPath = __DIR__ . '/' . hash('xxh128', 'v3foo') . '.php';
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('foo')->returns('Hello World');
        $files->expects('exists')->with(__DIR__)->returns(true);
        $files->expects('exists')->with($compiledPath)->returns(true);
        $files->expects('hash')->with($compiledPath, 'xxh128')->returns(hash('xxh128', 'Hello World<?php /**PATH foo ENDPATH**/ ?>'));
        $files->expects('lastModified')->with('foo')->returns(100);
        $files->expects('lastModified')->with($compiledPath)->returns(200);
        $files->expects('replace')->never();
        $compiler->compile('foo');
    }

    #[DataProvider('missingFileDuringTimestampReadProvider')]
    public function testCompileHandlesFilesDisappearingBeforeTimestampRead(
        int|false $sourceModified,
        int|false $compiledModified,
        bool $shouldRepublish
    ): void {
        $compiledPath = __DIR__ . '/' . hash('xxh128', 'v3foo') . '.php';
        $contents = 'Hello World<?php /**PATH foo ENDPATH**/ ?>';
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('foo')->returns('Hello World');
        $files->expects('exists')->with(__DIR__)->returns(true);
        $files->expects('exists')->with($compiledPath)->returns(true);
        $files->expects('hash')->with($compiledPath, 'xxh128')->returns(hash('xxh128', $contents));
        $files->expects('lastModified')->with('foo')->returns($sourceModified);
        $files->expects('lastModified')->with($compiledPath)->returns($compiledModified);

        $replaceExpectation = $files->expects('replace')->with($compiledPath, $contents);

        if ($shouldRepublish) {
            $replaceExpectation->times(1);
        } else {
            $replaceExpectation->never();
        }

        $compiler->compile('foo');
    }

    /**
     * Provide file timestamps for compile races.
     *
     * @return array<string, array{false|int, false|int, bool}>
     */
    public static function missingFileDuringTimestampReadProvider(): array
    {
        return [
            'source disappeared' => [false, 200, false],
            'compiled file disappeared' => [100, false, true],
            'source and compiled file disappeared' => [false, false, true],
        ];
    }

    public function testCompileRefreshesCacheTimestampIfUnchangedButExpired(): void
    {
        $files = new Filesystem;
        $directory = ParallelTesting::tempDir('ViewBladeCompiler');
        $source = $directory . '/source.blade.php';
        $cache = $directory . '/cache';

        try {
            $files->deleteDirectory($directory);
            $files->ensureDirectoryExists($cache);
            $files->put($source, 'Hello World');

            $compiler = new BladeCompiler($files, $cache);
            $compiler->compile($source);

            $compiled = $compiler->getCompiledPath($source);

            $compiledModified = time();
            $sourceModified = $compiledModified + 10;

            touch($source, $sourceModified);
            touch($compiled, $compiledModified);

            clearstatcache(true, $source);
            clearstatcache(true, $compiled);

            $this->assertTrue($compiler->isExpired($source));

            $compiler->compile($source);

            clearstatcache(true, $source);
            clearstatcache(true, $compiled);

            $this->assertGreaterThan($files->lastModified($source), $files->lastModified($compiled));
            $this->assertFalse($compiler->isExpired($source));
        } finally {
            $files->deleteDirectory($directory);
        }
    }

    public function testCompileCompilesAndGetThePath(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('foo')->returns('Hello World');
        $files->expects('exists')->with(__DIR__)->returns(true);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(false);
        $files->expects('replace')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php', 'Hello World<?php /**PATH foo ENDPATH**/ ?>');
        $compiler->compile('foo');
        $this->assertSame('foo', $compiler->getPath());
    }

    public function testCompileSetAndGetThePath(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $compiler->setPath('foo');
        $this->assertSame('foo', $compiler->getPath());
    }

    public function testCompileWithPathSetBefore(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('foo')->returns('Hello World');
        $files->expects('exists')->with(__DIR__)->returns(true);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(false);
        $files->expects('replace')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php', 'Hello World<?php /**PATH foo ENDPATH**/ ?>');
        $compiler->setPath('foo');
        $compiler->compile();
        $this->assertSame('foo', $compiler->getPath());
    }

    public function testCompilePathsAreIsolatedBetweenConcurrentCoroutines(): void
    {
        $firstCompiledPath = __DIR__ . '/' . hash('xxh128', 'v3first') . '.php';
        $secondCompiledPath = __DIR__ . '/' . hash('xxh128', 'v3second') . '.php';

        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('first')->resolves(function (): string {
            usleep(5000);

            return 'First';
        });
        $files->expects('get')->with('second')->returns('Second');
        $files->expects('exists')->times(2)->with(__DIR__)->returns(true);
        $files->expects('exists')->with($firstCompiledPath)->returns(false);
        $files->expects('exists')->with($secondCompiledPath)->returns(false);
        $files->expects('replace')->with($firstCompiledPath, 'First<?php /**PATH first ENDPATH**/ ?>');
        $files->expects('replace')->with($secondCompiledPath, 'Second<?php /**PATH second ENDPATH**/ ?>');

        parallel([
            'first' => fn () => $compiler->compile('first'),
            'second' => fn () => $compiler->compile('second'),
        ]);
    }

    public function testSectionNamesAreIsolatedBetweenConcurrentCompilations(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $firstPaused = new Channel(1);
        $releaseFirst = new Channel(1);

        $compiler->directive('pause', function (string $expression) use ($firstPaused, $releaseFirst): string {
            $firstPaused->push(true);
            $releaseFirst->pop();

            return '';
        });

        try {
            $results = parallel([
                'first' => fn (): string => $compiler->compileString("@section('first') @pause @parent"),
                'second' => function () use ($compiler, $firstPaused, $releaseFirst): string {
                    $firstPaused->pop();
                    $compiled = $compiler->compileString("@section('second') @parent");
                    $releaseFirst->push(true);

                    return $compiled;
                },
            ]);
        } finally {
            $firstPaused->close();
            $releaseFirst->close();
        }

        $this->assertStringContainsString("Factory::parentPlaceholder('first')", $results['first']);
        $this->assertStringContainsString("Factory::parentPlaceholder('second')", $results['second']);
    }

    public function testStandaloneParentUsesTheEmptySectionPlaceholder(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $compiler->compileString("@section('prior')");

        $this->assertSame(
            "<?php echo \\Hypervel\\View\\Factory::parentPlaceholder(''); ?>",
            $compiler->compileString('@parent')
        );
    }

    public function testRawBlocksAreClearedAfterCompilationFailure(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $failure = new RuntimeException('failed');
        $caught = null;

        $compiler->directive('fail', fn (): never => throw $failure);

        try {
            $compiler->compileString('@verbatim {{ $retained }} @endverbatim @fail');
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $contextKey = (new ReflectionClassConstant(BladeCompiler::class, 'RAW_BLOCKS_CONTEXT_KEY'))->getValue();

        $this->assertSame($failure, $caught);
        $this->assertSame([], CoroutineContext::get($contextKey, []));
        $this->assertSame(' {{ $fresh }} ', $compiler->compileString('@verbatim {{ $fresh }} @endverbatim'));
    }

    public function testEchoFormatDefaultIsVisibleInsideSiblingCoroutines(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $compiler->setEchoFormat('boot(%s)');

        $results = parallel([
            'first' => fn (): string => $compiler->compileString('{{ $first }}'),
            'second' => fn (): string => $compiler->compileString('{{ $second }}'),
        ]);

        $this->assertSame('<?php echo boot($first); ?>', $results['first']);
        $this->assertSame('<?php echo boot($second); ?>', $results['second']);
    }

    public function testEchoFormatOverridesAreNestedAndRestored(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $compiler->setEchoFormat('boot(%s)');

        $result = $compiler->usingEchoFormat('outer(%s)', function () use ($compiler): string {
            $inner = $compiler->usingEchoFormat(
                'inner(%s)',
                fn (): string => $compiler->compileString('{{ $value }}')
            );

            return $inner . '|' . $compiler->compileString('{{ $value }}');
        });

        $this->assertSame(
            '<?php echo inner($value); ?>|<?php echo outer($value); ?>',
            $result
        );
        $this->assertSame('<?php echo boot($value); ?>', $compiler->compileString('{{ $value }}'));
    }

    public function testEchoFormatOverrideIsRestoredAfterFailure(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $compiler->setEchoFormat('boot(%s)');

        try {
            $compiler->usingEchoFormat('temporary(%s)', fn (): never => throw new RuntimeException('failed'));
        } catch (RuntimeException $exception) {
            $this->assertSame('failed', $exception->getMessage());
        }

        $this->assertSame('<?php echo boot($value); ?>', $compiler->compileString('{{ $value }}'));
    }

    public function testEchoFormatOverrideIsIsolatedBetweenConcurrentCompilations(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $compiler->setEchoFormat('boot(%s)');
        $firstPaused = new Channel(1);
        $releaseFirst = new Channel(1);

        try {
            $results = parallel([
                'first' => fn (): string => $compiler->usingEchoFormat(
                    'first(%s)',
                    function () use ($compiler, $firstPaused, $releaseFirst): string {
                        $firstPaused->push(true);
                        $releaseFirst->pop();

                        return $compiler->compileString('{{ $value }}');
                    }
                ),
                'second' => function () use ($compiler, $firstPaused, $releaseFirst): string {
                    $firstPaused->pop();
                    $compiled = $compiler->compileString('{{ $value }}');
                    $releaseFirst->push(true);

                    return $compiled;
                },
            ]);
        } finally {
            $firstPaused->close();
            $releaseFirst->close();
        }

        $this->assertSame('<?php echo first($value); ?>', $results['first']);
        $this->assertSame('<?php echo boot($value); ?>', $results['second']);
    }

    public function testFooterExtensionContract(): void
    {
        $compiler = new TestableBladeCompiler($this->getFiles(), __DIR__);

        $compiler->pushTestFooter('first');
        $compiler->pushTestFooter('second');

        $this->assertSame("body\nsecond\nfirst", $compiler->addTestFooters("\nbody"));
    }

    public function testEndDirectiveExtensionContracts(): void
    {
        $compiler = new TestableBladeCompiler($this->getFiles(), __DIR__);

        $this->assertSame(
            "session:('session') error:('error') context:('context')",
            $compiler->compileString("@endsession('session') @enderror('error') @endcontext('context')")
        );
    }

    public function testParenthesisGuardRejectsIncompleteExpressions(): void
    {
        $compiler = new TestableBladeCompiler($this->getFiles(), __DIR__);

        $this->assertFalse($compiler->hasBalancedParentheses('example('));
    }

    public function testRawTagsCanBeSetToLegacyValues(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $compiler->setEchoFormat('%s');

        $this->assertSame('<?php echo e($name); ?>', $compiler->compileString('{{{ $name }}}'));
        $this->assertSame('<?php echo $name; ?>', $compiler->compileString('{{ $name }}'));
        $this->assertSame('<?php echo $name; ?>', $compiler->compileString('{{
            $name
        }}'));
    }

    #[DataProvider('appendViewPathDataProvider')]
    public function testIncludePathToTemplate(string $content, string $compiled): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('foo')->returns($content);
        $files->expects('exists')->with(__DIR__)->returns(true);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php')->returns(false);
        $files->expects('replace')->with(__DIR__ . '/' . hash('xxh128', 'v3foo') . '.php', $compiled);

        $compiler->compile('foo');
    }

    /**
     * Provide templates and their compiled path comments.
     *
     * @return array<string, array{string, string}>
     */
    public static function appendViewPathDataProvider(): array
    {
        return [
            'No PHP blocks' => [
                'Hello World',
                'Hello World<?php /**PATH foo ENDPATH**/ ?>',
            ],
            'Single PHP block without closing ?>' => [
                '<?php echo $path',
                '<?php echo $path ?><?php /**PATH foo ENDPATH**/ ?>',
            ],
            'Ending PHP block.' => [
                'Hello world<?php echo $path ?>',
                'Hello world<?php echo $path ?><?php /**PATH foo ENDPATH**/ ?>',
            ],
            'Ending PHP block without closing ?>' => [
                'Hello world<?php echo $path',
                'Hello world<?php echo $path ?><?php /**PATH foo ENDPATH**/ ?>',
            ],
            'PHP block between content.' => [
                'Hello world<?php echo $path ?>Hi There',
                'Hello world<?php echo $path ?>Hi There<?php /**PATH foo ENDPATH**/ ?>',
            ],
            'Multiple PHP blocks.' => [
                'Hello world<?php echo $path ?>Hi There<?php echo $path ?>Hello Again',
                'Hello world<?php echo $path ?>Hi There<?php echo $path ?>Hello Again<?php /**PATH foo ENDPATH**/ ?>',
            ],
            'Multiple PHP blocks without closing ?>' => [
                'Hello world<?php echo $path ?>Hi There<?php echo $path',
                'Hello world<?php echo $path ?>Hi There<?php echo $path ?><?php /**PATH foo ENDPATH**/ ?>',
            ],
            'Short open echo tag' => [
                'Hello world<?= echo $path',
                'Hello world<?= echo $path ?><?php /**PATH foo ENDPATH**/ ?>',
            ],
            'Echo XML declaration' => [
                '<?php echo \'<?xml version="1.0" encoding="UTF-8"?>\';',
                '<?php echo \'<?xml version="1.0" encoding="UTF-8"?>\'; ?><?php /**PATH foo ENDPATH**/ ?>',
            ],
        ];
    }

    public function testDontIncludeEmptyPath(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('')->returns('Hello World');
        $files->expects('exists')->with(__DIR__)->returns(true);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v3') . '.php')->returns(false);
        $files->expects('replace')->with(__DIR__ . '/' . hash('xxh128', 'v3') . '.php', 'Hello World');
        $compiler->setPath('');
        $compiler->compile();
    }

    // REMOVED: testDontIncludeNullPath supplies null to string-only compiler and filesystem paths.

    public function testIncludesZeroPath(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);
        $files->expects('get')->with('0')->returns('Hello World');
        $files->expects('exists')->with(__DIR__)->returns(true);
        $files->expects('exists')->with(__DIR__ . '/' . hash('xxh128', 'v30') . '.php')->returns(false);
        $files->expects('replace')->with(__DIR__ . '/' . hash('xxh128', 'v30') . '.php', 'Hello World<?php /**PATH 0 ENDPATH**/ ?>');
        $compiler->compile('0');
        $this->assertSame('0', $compiler->getPath());
    }

    public function testShouldStartFromStrictTypesDeclaration(): void
    {
        $compiler = new BladeCompiler($this->getFiles(), __DIR__);
        $strictTypeDecl = "<?php\ndeclare(strict_types = 1);";
        $this->assertSame(substr(
            $compiler->compileString("<?php\ndeclare(strict_types = 1);\nHello World"),
            0,
            strlen($strictTypeDecl)
        ), $strictTypeDecl);
    }

    public function testComponentAliasesCanBeConventionallyDetermined(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->component('App\Foo\Bar');
        $this->assertEquals(['bar' => 'App\Foo\Bar'], $compiler->getClassComponentAliases());

        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->component('App\Foo\Bar', null, 'prefix');
        $this->assertEquals(['prefix-bar' => 'App\Foo\Bar'], $compiler->getClassComponentAliases());

        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->component('App\View\Components\Forms\Input');
        $this->assertEquals(['forms:input' => 'App\View\Components\Forms\Input'], $compiler->getClassComponentAliases());

        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->component('App\View\Components\Forms\Input', null, 'prefix');
        $this->assertEquals(['prefix-forms:input' => 'App\View\Components\Forms\Input'], $compiler->getClassComponentAliases());
    }

    public function testComponentAliasesUseAliasFirstOrder(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->component('package-alert', 'App\View\Components\Alert');
        $this->assertEquals(['package-alert' => 'App\View\Components\Alert'], $compiler->getClassComponentAliases());

        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->component('App\View\Components\Alert', 'package-alert');
        $this->assertArrayNotHasKey('package-alert', $compiler->getClassComponentAliases());
        $this->assertEquals(['App\View\Components\Alert' => 'package-alert'], $compiler->getClassComponentAliases());
    }

    public function testAnonymousComponentNamespacesCanBeStored(): void
    {
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->anonymousComponentNamespace(' public/frontend ', 'frontend');
        $this->assertEquals(['frontend' => 'public.frontend'], $compiler->getAnonymousComponentNamespaces());

        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->anonymousComponentNamespace('public/frontend/', 'frontend');
        $this->assertEquals(['frontend' => 'public.frontend'], $compiler->getAnonymousComponentNamespaces());

        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->anonymousComponentNamespace('/admin/components', 'admin');
        $this->assertEquals(['admin' => 'admin.components'], $compiler->getAnonymousComponentNamespaces());

        // Test directory is automatically inferred from the prefix if not given.
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->anonymousComponentNamespace('frontend');
        $this->assertEquals(['frontend' => 'frontend'], $compiler->getAnonymousComponentNamespaces());

        // Test that the prefix can also contain dots.
        $compiler = new BladeCompiler($files = $this->getFiles(), __DIR__);

        $compiler->anonymousComponentNamespace('frontend/auth', 'frontend.auth');
        $this->assertEquals(['frontend.auth' => 'frontend.auth'], $compiler->getAnonymousComponentNamespaces());
    }

    /**
     * Create a mocked filesystem.
     */
    protected function getFiles(): Filesystem&DoubleInterface
    {
        return Double::for(Filesystem::class)->strict();
    }
}

class TestableBladeCompiler extends BladeCompiler
{
    /**
     * Append the stored footers to the compiled template.
     */
    public function addTestFooters(string $result): string
    {
        return $this->addFooters($result);
    }

    /**
     * Store a footer for the current compilation.
     */
    public function pushTestFooter(string $footer): void
    {
        $this->pushFooter($footer);
    }

    /**
     * Determine if the expression has balanced parentheses.
     */
    public function hasBalancedParentheses(string $expression): bool
    {
        return $this->hasEvenNumberOfParentheses($expression);
    }

    /**
     * Expose the expression passed to the endsession compiler.
     */
    protected function compileEndsession(?string $expression): string
    {
        return 'session:' . $expression;
    }

    /**
     * Expose the expression passed to the enderror compiler.
     */
    protected function compileEnderror(?string $expression): string
    {
        return 'error:' . $expression;
    }

    /**
     * Expose the expression passed to the endcontext compiler.
     */
    protected function compileEndcontext(?string $expression): string
    {
        return 'context:' . $expression;
    }
}
