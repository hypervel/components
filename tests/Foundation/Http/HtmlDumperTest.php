<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Http;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Http\HtmlDumper;
use Hypervel\Tests\TestCase;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\VarDumper\Caster\ReflectionCaster;
use Symfony\Component\VarDumper\Cloner\VarCloner;

use function array_merge;
use function file_get_contents;
use function Hypervel\Coroutine\parallel;
use function stream_get_meta_data;
use function substr_count;
use function tmpfile;
use function unlink;
use function usleep;

class HtmlDumperTest extends TestCase
{
    protected Repository $config;

    protected Application $container;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = $this->getConfig();

        $this->container = new Application;
        $this->container->singleton('config', fn () => $this->config);

        HtmlDumper::resolveDumpSourceUsing(function () {
            return [
                '/my-work-director/app/routes/console.php',
                'app/routes/console.php',
                18,
            ];
        });
    }

    protected function getConfig(array $config = []): Repository
    {
        return new Repository(array_merge([
            'app' => ['url' => 'http://localhost'],
            'view' => ['config' => ['view_path' => 'view_path']],
        ], $config));
    }

    public function testString(): void
    {
        $output = $this->dump('string');

        $expected = "string</span>\"<span style=\"color: #A0A0A0;\"> // app/routes/console.php:18</span>\n</pre>";

        $this->assertStringContainsString($expected, $output);
    }

    public function testInteger(): void
    {
        $output = $this->dump(1);

        $expected = "1</span><span style=\"color: #A0A0A0;\"> // app/routes/console.php:18</span>\n</pre>";

        $this->assertStringContainsString($expected, $output);
    }

    public function testFloat(): void
    {
        $output = $this->dump(1.1);

        $expected = "1.1</span><span style=\"color: #A0A0A0;\"> // app/routes/console.php:18</span>\n</pre>";

        $this->assertStringContainsString($expected, $output);
    }

    public function testArray(): void
    {
        $output = $this->dump(['string', 1, 1.1, ['string', 1, 1.1]]);

        $expected = '<samp data-depth=1 class=sf-dump-expanded><span style="color: #A0A0A0;"> // app/routes/console.php:18</span>';

        $this->assertStringContainsString($expected, $output);
    }

    public function testBoolean(): void
    {
        $output = $this->dump(true);

        $expected = "true</span><span style=\"color: #A0A0A0;\"> // app/routes/console.php:18</span>\n</pre>";

        $this->assertStringContainsString($expected, $output);
    }

    public function testObject(): void
    {
        $user = new stdClass;
        $user->name = 'Guus';

        $output = $this->dump($user);

        $expected = '<samp data-depth=1 class=sf-dump-expanded><span style="color: #A0A0A0;"> // app/routes/console.php:18</span>';

        $this->assertStringContainsString($expected, $output);
    }

    public function testNull(): void
    {
        $output = $this->dump(null);

        $expected = "null</span><span style=\"color: #A0A0A0;\"> // app/routes/console.php:18</span>\n</pre>";

        $this->assertStringContainsString($expected, $output);
    }

    public function testUnresolvableSource(): void
    {
        HtmlDumper::resolveDumpSourceUsing(fn () => null);

        $output = $this->dump('string');

        $expected = "string</span>\"\n</pre>";

        $this->assertStringContainsString($expected, $output);
    }

    public function testWhenIsFileViewIsNotViewCompiled(): void
    {
        $file = '/my-work-directory/routes/web.php';

        $dumper = new HtmlDumper(
            '/my-work-directory',
            '/my-work-directory/storage/framework/views'
        );

        $reflection = new ReflectionClass($dumper);
        $method = $reflection->getMethod('isCompiledViewFile');
        $isCompiledViewFile = $method->invoke($dumper, $file);

        $this->assertFalse($isCompiledViewFile);
    }

    public function testWhenIsFileViewIsViewCompiled(): void
    {
        $file = '/my-work-directory/storage/framework/views/6687c33c38b71a8560.php';

        $dumper = new HtmlDumper(
            '/my-work-directory',
            '/my-work-directory/storage/framework/views'
        );

        $reflection = new ReflectionClass($dumper);
        $method = $reflection->getMethod('isCompiledViewFile');
        $isCompiledViewFile = $method->invoke($dumper, $file);

        $this->assertTrue($isCompiledViewFile);
    }

    public function testGetOriginalViewCompiledFile(): void
    {
        $compiled = __DIR__ . '/../Fixtures/fake-compiled-view.php';
        $original = '/my-work-directory/resources/views/welcome.blade.php';

        $dumper = new HtmlDumper(
            '/my-work-directory',
            '/my-work-directory/storage/framework/views'
        );

        $reflection = new ReflectionClass($dumper);
        $method = $reflection->getMethod('getOriginalFileForCompiledView');

        $this->assertSame($original, $method->invoke($dumper, $compiled));
    }

    public function testWhenGetOriginalViewCompiledFileFails(): void
    {
        $compiled = __DIR__ . '/../Fixtures/fake-compiled-view-without-source-map.php';
        $original = $compiled;

        $dumper = new HtmlDumper(
            '/my-work-directory',
            '/my-work-directory/storage/framework/views'
        );

        $reflection = new ReflectionClass($dumper);
        $method = $reflection->getMethod('getOriginalFileForCompiledView');

        $this->assertSame($original, $method->invoke($dumper, $compiled));
    }

    public function testUnresolvableLine(): void
    {
        HtmlDumper::resolveDumpSourceUsing(function () {
            return [
                '/my-work-directory/resources/views/welcome.blade.php',
                'resources/views/welcome.blade.php',
                null,
            ];
        });

        $output = $this->dump('hey from view');

        $expected = "hey from view</span>\"<span style=\"color: #A0A0A0;\"> // resources/views/welcome.blade.php</span>\n</pre>";

        $this->assertStringContainsString($expected, $output);
    }

    public function testHref(): void
    {
        $dumper = new HtmlDumper(
            '/my-work-directory',
            '/my-work-directory/storage/framework/views'
        );

        // Failure...
        $href = (fn () => $this->resolveSourceHref(
            '/my-work-directory/app/my-file',
            10,
        ))->call($dumper);
        $this->assertNull($href);

        Container::setInstance($this->container);
        $resolveSourceHref = fn () => (fn () => $this->resolveSourceHref(
            '/my-work-directory/app/my-file',
            10,
        ))->call($dumper);

        // Empty...
        $this->assertNull($resolveSourceHref());

        // When editor name is provided...
        $this->config->set('app.editor', 'phpstorm');
        $this->assertSame(
            'phpstorm://open?file=/my-work-directory/app/my-file&line=10',
            $resolveSourceHref()
        );

        // When editor name is provided on array format...
        $this->config->set('app.editor', ['name' => 'phpstorm']);
        $this->assertSame(
            'phpstorm://open?file=/my-work-directory/app/my-file&line=10',
            $resolveSourceHref()
        );

        // When editor name and base path is provided on array format...
        $this->config->set('app.editor', ['name' => 'phpstorm', 'base_path' => '/my-docker-work-directory']);
        $this->assertSame(
            'phpstorm://open?file=/my-docker-work-directory/app/my-file&line=10',
            $resolveSourceHref()
        );

        $this->assertSame(
            'phpstorm://open?file=/my-work-directory-shared/example.blade.php&line=10',
            (fn () => $this->resolveSourceHref('/my-work-directory-shared/example.blade.php', 10))->call($dumper),
        );

        $this->config->set('app.editor', ['name' => 'phpstorm', 'base_path' => '/my-docker-work-directory/']);
        $this->assertSame(
            'phpstorm://open?file=/my-docker-work-directory/app/my-file&line=10',
            $resolveSourceHref()
        );

        // A literal false disables base-path replacement.
        $this->config->set('app.editor', ['name' => 'phpstorm', 'base_path' => false]);
        $this->assertSame(
            'phpstorm://open?file=/my-work-directory/app/my-file&line=10',
            $resolveSourceHref()
        );

        // Other falsy replacement values remain valid replacements.
        $this->config->set('app.editor', ['name' => 'phpstorm', 'base_path' => '']);
        $this->assertSame(
            'phpstorm://open?file=/app/my-file&line=10',
            $resolveSourceHref()
        );

        // When href is provided on array format...
        $this->config->set('app.editor', ['href' => 'vscode://open?file={file}&line={line}']);
        $this->assertSame(
            'vscode://open?file=/my-work-directory/app/my-file&line=10',
            $resolveSourceHref()
        );

        // When href and base path is provided on array format...
        $this->config->set('app.editor', ['href' => 'vscode://open?file={file}&line={line}', 'base_path' => '/my-docker-work-directory']);
        $this->assertSame(
            'vscode://open?file=/my-docker-work-directory/app/my-file&line=10',
            $resolveSourceHref()
        );

        // When editor name is provided...
        $this->config->set('app.editor', 'sublime');
        $this->assertSame('subl://open?url=file:///my-work-directory/app/my-file&line=10', $resolveSourceHref());

        // Missing line
        $this->config->set('app.editor', ['name' => 'vscode', 'base_path' => '/my-docker-work-directory']);

        $href = (fn () => $this->resolveSourceHref(
            '/my-work-directory/app/my-file',
            null,
        ))->call($dumper);
        $this->assertSame(
            'vscode://file//my-docker-work-directory/app/my-file:1',
            $href,
        );
    }

    public function testSourceHrefPreservesCancellationDuringConfigurationResolution(): void
    {
        $cancellation = new CanceledException('canceled');
        $this->container->forgetInstance('config');
        $this->container->bind('config', fn () => throw $cancellation);
        Container::setInstance($this->container);
        $dumper = new HtmlDumper(
            '/my-work-directory',
            '/my-work-directory/storage/framework/views',
        );

        try {
            (fn () => $this->resolveSourceHref(
                '/my-work-directory/app/my-file',
                10,
            ))->call($dumper);

            $this->fail('The cancellation was not preserved.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testDumpingGuardIsClearedWhenSourceResolutionThrows(): void
    {
        $exception = new RuntimeException('source resolution failed');
        HtmlDumperFixture::resolveDumpSourceUsing(static function () use ($exception): never {
            throw $exception;
        });

        $dumper = new HtmlDumperFixture(
            '/my-work-directory',
            '/my-work-directory/storage/framework/views',
        );

        try {
            $dumper->dumpWithSource((new VarCloner)->cloneVar('value'));
            $this->fail('Expected source resolution to fail.');
        } catch (RuntimeException $throwable) {
            $this->assertSame($exception, $throwable);
        }

        $this->assertFalse(CoroutineContext::has(HtmlDumperFixture::dumpingContextKey()));
    }

    public function testConcurrentDumpsEachIncludeTheirSource(): void
    {
        HtmlDumperFixture::resolveDumpSourceUsing(static function (): array {
            usleep(10_000);

            return [
                '/my-work-directory/app/routes/console.php',
                'app/routes/console.php',
                18,
            ];
        });

        $outputFile = stream_get_meta_data(tmpfile())['uri'];
        $dumper = new HtmlDumperFixture(
            '/my-work-directory',
            '/my-work-directory/storage/framework/views',
        );
        $dumper->setOutput($outputFile);
        $cloner = new VarCloner;

        parallel([
            fn () => $dumper->dumpWithSource($cloner->cloneVar('first')),
            fn () => $dumper->dumpWithSource($cloner->cloneVar('second')),
        ]);

        $contents = file_get_contents($outputFile);
        @unlink($outputFile);

        $this->assertIsString($contents);
        $this->assertSame(2, substr_count($contents, '// app/routes/console.php:18'));
    }

    protected function dump(mixed $value): string
    {
        $outputFile = stream_get_meta_data(tmpfile())['uri'];

        $dumper = new HtmlDumper(
            '/my-work-directory',
            '/my-work-directory/storage/framework/views'
        );

        $dumper->setOutput($outputFile);

        $cloner = tap(new VarCloner)->addCasters(ReflectionCaster::UNSET_CLOSURE_FILE_INFO);

        $dumper->dumpWithSource($cloner->cloneVar($value));

        $contents = file_get_contents($outputFile);
        @unlink($outputFile);

        if ($contents === false) {
            throw new RuntimeException('Unable to read the dump output.');
        }

        return $contents;
    }
}

class HtmlDumperFixture extends HtmlDumper
{
    public static function dumpingContextKey(): string
    {
        return self::DUMPING_CONTEXT_KEY;
    }
}
