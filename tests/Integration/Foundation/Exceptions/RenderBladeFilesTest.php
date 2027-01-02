<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Exceptions;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Exceptions\Renderer\Exception;
use Hypervel\Foundation\Exceptions\Renderer\Frame;
use Hypervel\Foundation\Exceptions\Renderer\Listener;
use Hypervel\Foundation\Exceptions\Renderer\Mappers\BladeMapper;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\Redactor;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\DynamicComponent;
use Hypervel\View\Engines\EngineResolver;
use Hypervel\View\ViewException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Throwable;

use function array_filter;
use function array_values;
use function compact;
use function dirname;
use function explode;
use function Hypervel\Testbench\after_resolving;
use function Hypervel\Testbench\package_path;
use function substr_count;
use function symlink;

#[WithConfig('app.debug', true)]
class RenderBladeFilesTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Define the test environment.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('view.compiled_extension', 'cache');

        after_resolving($app, 'view.engine.resolver', function (EngineResolver $resolver): void {
            $resolver->resolve('blade')->getCompiler()->withoutComponentTags();
        });
    }

    #[WithConfig('app.editor', ['name' => 'phpstorm', 'base_path' => '/workspace'])]
    public function testEditorLinkMapsTheProjectPathToTheLocalDirectory(): void
    {
        $frame = new Frame(new FlattenException, [], ['file' => __FILE__, 'line' => 7], __DIR__, __DIR__ . '/vendor');

        $this->assertSame('phpstorm://open?file=/workspace/RenderBladeFilesTest.php&line=7', $frame->editorHref());
    }

    public function testFormattedSourceTooltipRendersMultilineSafely(): void
    {
        $frame = new class {
            /**
             * Get the frame's class.
             */
            public function class(): null
            {
                return null;
            }

            /**
             * Get the frame's call operator.
             */
            public function operator(): string
            {
                return '';
            }

            /**
             * Get the frame's callable.
             */
            public function callable(): string
            {
                return 'throw';
            }

            /**
             * Get the frame's source code.
             */
            public function source(): string
            {
                return "Foo::bar(1)\nAnother line";
            }
        };

        $path = package_path('src/foundation/resources/exceptions/renderer/components/formatted-source.blade.php');

        $html = (string) $this->app->make('view')->file($path, ['frame' => $frame])->render();

        $this->assertStringContainsString('data-tippy-content="', $html);
        $this->assertStringNotContainsString('<br', $html);
    }

    public function testQueryTooltipRendersMultilineSafely(): void
    {
        $sql = "SELECT * FROM tests\nWHERE id = 1";
        $queries = [['connectionName' => 'mysql', 'sql' => $sql, 'time' => 1.23]];

        $path = package_path('src/foundation/resources/exceptions/renderer/components/query.blade.php');

        $html = (string) $this->app->make('view')->file($path, ['queries' => $queries])->render();

        $this->assertStringContainsString('data-tippy-content="' . $sql . '"', $html);
        $this->assertStringNotContainsString('&lt;br', $html);
    }

    public function testRequestHeaderTooltipRendersMultilineSafely(): void
    {
        $headers = ['X-Test' => "A\nB<script>bad()</script>"];

        $path = package_path('src/foundation/resources/exceptions/renderer/components/request-header.blade.php');

        $html = (string) $this->app->make('view')->file($path, ['headers' => $headers])->render();

        $this->assertStringContainsString('data-tippy-content="', $html);
        $this->assertStringNotContainsString('<br', $html);
        $this->assertStringContainsString('&lt;script&gt;bad()&lt;/script&gt;', $html);
    }

    public function testRequestUrlIsRenderedSafelyInJavaScript(): void
    {
        $exception = new Exception(
            FlattenException::createFromThrowable(new RuntimeException),
            Request::create("http://localhost/');alert(1);//?token=private-token"),
            new Listener,
            __DIR__,
            __DIR__ . '/vendor',
            $this->app->make(Redactor::class),
        );
        $url = $exception->requestUrl();
        $encodedUrl = 'http:\/\/localhost\/\u0027);alert(1);\/\/?token=REDACTED';

        $path = package_path('src/foundation/resources/exceptions/renderer/components/request-url.blade.php');

        $html = (string) $this->app->make('view')->file($path, compact('exception', 'url'))->render();

        $this->assertStringContainsString(
            "await window.copyToClipboard('{$encodedUrl}');",
            $html,
        );
        $this->assertStringNotContainsString("await window.copyToClipboard('{$url}');", $html);
        $this->assertStringNotContainsString('private-token', $html);
    }

    public function testRoutingTooltipRendersMultilineSafely(): void
    {
        $routing = ['URI' => "users/1\nedit"];

        $path = package_path('src/foundation/resources/exceptions/renderer/components/routing.blade.php');

        $html = (string) $this->app->make('view')->file($path, ['routing' => $routing])->render();

        $this->assertStringContainsString('data-tippy-content="', $html);
        $this->assertStringNotContainsString('<br', $html);
    }

    public function testBladeMapperSkipsMissingOriginalAndCompiledPaths(): void
    {
        $compiler = $this->app->make('blade.compiler');
        $path = ParallelTesting::tempDir('MissingBladeSource') . '/missing.blade.php';
        $compiled = $compiler->getCompiledPath($path);
        $files = new Filesystem;
        $files->delete($compiled);
        $mapper = $this->app->make(BladeMapper::class);

        $this->assertNull($mapper->findCompiledView($compiled));

        try {
            $files->ensureDirectoryExists(dirname($compiled));
            $files->put($compiled, '/**PATH ' . $path . ' ENDPATH**/');
            $this->assertNull($mapper->findCompiledView($compiled));
        } finally {
            $files->delete($compiled);
        }
    }

    #[TestWith([false, false], 'default echo format')]
    #[TestWith([true, false], 'custom echo format')]
    #[TestWith([true, true], 'custom echo format with symlinked cache')]
    public function testBladeMapperFindsTheSourceAfterRenderingHasUnwound(bool $customFormat, bool $symlinkedCache): void
    {
        $files = new Filesystem;
        $directory = ParallelTesting::tempDir('RenderBladeFilesTest');
        $files->deleteDirectory($directory);
        $files->ensureDirectoryExists($directory);
        $path = $directory . '/failing.blade.php';
        $files->put($directory . '/other.blade.php', 'Another view');
        $files->put($path, "/**PATH {$directory}/other.blade.php ENDPATH**/\n{{ missing_blade_mapping_test_function() }}");

        try {
            if ($symlinkedCache) {
                $files->ensureDirectoryExists($directory . '/compiled');
                symlink($directory . '/compiled', $directory . '/linked');
                config(['view.compiled' => $directory . '/linked']);
                $this->app->forgetInstance('blade.compiler');
                $this->app->make('view.engine.resolver')->forget('blade');
            }

            $compiler = $this->app->make('blade.compiler');
            $render = fn (): string => $this->app->make('view')->file($path)->render();

            try {
                $customFormat
                    ? $compiler->usingEchoFormat('strtoupper(e(%s))', $render)
                    : $render();
                $this->fail('The view did not fail.');
            } catch (ViewException $exception) {
                $this->assertStringEndsWith("(View: {$path})", $exception->getMessage());
                $mapped = $this->app->make(BladeMapper::class)->map(FlattenException::createFromThrowable($exception));
                $frames = array_values(array_filter($mapped->getTrace(), static fn (array $frame): bool => ($frame['file'] ?? null) === $path));
                $this->assertNotEmpty($frames);
                $this->assertSame(2, $frames[0]['line']);
            }
        } finally {
            $files->deleteDirectory($directory);
        }
    }

    public function testBladeMapperKeepsComponentAttributesIntact(): void
    {
        $files = new Filesystem;
        $directory = ParallelTesting::tempDir('BladeMapperComponent');
        $files->deleteDirectory($directory);
        $files->ensureDirectoryExists($directory);
        $path = $directory . '/component.blade.php';

        try {
            $files->put($path, <<<'BLADE'
                <x-box @click="open" @class(['active']) {{ $attributes }}>
                    {{ missing_function() }}
                </x-box>
                BLADE);

            $compiler = new BladeCompiler($files, $directory);
            $compiler->component('box', DynamicComponent::class);
            $compiler->compile($path);
            $compiled = $files->get($compiler->getCompiledPath($path));
            $line = 1 + substr_count(explode('missing_function()', $compiled)[0], "\n");

            $exceptions = Exceptions::fake();
            $this->assertSame(2, (new BladeMapper($compiler))->detectLineNumber($path, $line));
            $exceptions->assertNothingReported();
        } finally {
            $files->deleteDirectory($directory);
        }
    }

    public function testBladeMapperPreservesCompiledLineWhenOriginalDisappears(): void
    {
        $this->assertSame(
            37,
            $this->app->make(BladeMapper::class)->detectLineNumber(
                ParallelTesting::tempDir('MissingBladeSource') . '/missing.blade.php',
                37,
            ),
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBladeMapperPreservesCancellationDuringSourceMapping(bool $throwingCleanup): void
    {
        $cancellation = new CanceledException('canceled');
        $cancellation = $throwingCleanup ? new RuntimeException('cleanup failed', 0, $cancellation) : $cancellation;
        $compiler = Double::for(BladeCompiler::class)->strict();
        $compiler->expects('compileString')->throws($cancellation);
        $method = new ReflectionMethod(BladeMapper::class, 'compileSourcemap');

        try {
            $method->invoke(new BladeMapper($compiler), 'plain text');

            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }
}
