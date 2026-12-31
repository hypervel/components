<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Sentry\Tracing\ViewEngineDecorator;
use Hypervel\Support\Facades\Blade;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\View\Component;
use Hypervel\View\RawTemplate;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function file_put_contents;
use function hash;
use function time;
use function touch;

class ViewClearCommandTest extends TestCase
{
    use VerifiesDoubles;

    protected string $compiledPath;

    protected function defineEnvironment(Application $app): void
    {
        $this->compiledPath = ParallelTesting::tempDir('ViewClearCommandTest');
        (new Filesystem)->ensureDirectoryExists($this->compiledPath);
        $app->make('config')->set('view.compiled', $this->compiledPath);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->compiledPath);

        parent::tearDown();
    }

    public function testViewClearCommandDeletesEveryCompiledView(): void
    {
        $resolver = $this->app->make('view.engine.resolver');
        $resolver->register('blade', static fn () => throw new RuntimeException('Clearing views must not build an unused engine.'));

        file_put_contents($this->compiledPath . '/first.php', 'first');
        mkdir($this->compiledPath . '/nested');
        file_put_contents($this->compiledPath . '/nested/second.php', 'second');

        $this->artisan('view:clear')
            ->assertOutputContains('Compiled views cleared successfully.')
            ->assertSuccessful();

        $this->assertSame(['.', '..'], scandir($this->compiledPath));
    }

    public function testViewClearCommandAllowsInlineViewsToBeRenderedAgainInTheSameProcess(): void
    {
        $contents = 'Hello {{ $name }}';
        $source = $this->compiledPath . '/' . hash('xxh128', $contents) . '.blade.php';
        $compiled = $this->app->make('blade.compiler')->getCompiledPath($source);

        $this->assertSame('Hello Taylor', Blade::render($contents, ['name' => 'Taylor']));
        $this->assertFileExists($source);
        $this->assertFileExists($compiled);

        $this->artisan('view:clear')->assertSuccessful();

        $this->assertFileDoesNotExist($source);
        $this->assertFileDoesNotExist($compiled);
        $this->assertSame('Hello Taylor', Blade::render($contents, ['name' => 'Taylor']));
        $this->assertFileExists($source);
        $this->assertFileExists($compiled);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function testInlineComponentsRenderAfterAnotherProcessClearsCompiledViews(int $rendersBeforeClearing): void
    {
        for ($render = 0; $render < $rendersBeforeClearing; ++$render) {
            $this->assertSame('View clear', Blade::renderComponent(new ViewClearInlineComponent));
            $this->assertSame('Raw view clear', Blade::renderComponent(new ViewClearRawTemplateComponent));
        }

        // The command run from another process deletes the files but cannot flush this worker's caches.
        (new Filesystem)->cleanDirectory($this->compiledPath);

        $this->assertSame('View clear', Blade::renderComponent(new ViewClearInlineComponent));
        $this->assertSame('Raw view clear', Blade::renderComponent(new ViewClearRawTemplateComponent));
    }

    public function testViewClearCommandAttemptsEveryEntryAndPreservesTheEarliestFailure(): void
    {
        $first = $this->compiledPath . '/first.php';
        $second = $this->compiledPath . '/second.php';
        $exception = new RuntimeException('first deletion failed');
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('glob')
            ->with($this->compiledPath . '/*')
            ->returns([$first, $second]);
        $files->expects('isDirectory')->with($first)->returns(false);
        $files->expects('delete')->with($first)->throws($exception);
        $files->expects('isDirectory')->with($second)->returns(false);
        $files->expects('delete')->with($second)->returns(false);
        $files->expects('exists')->with($second)->returns(true);
        $this->app->instance(Filesystem::class, $files);

        $this->expectExceptionObject($exception);

        (void) $this->artisan('view:clear');
    }

    public function testViewClearCommandInvalidatesFreshnessEvenWhenDeletionFails(): void
    {
        $resolver = $this->app->make('view.engine.resolver');
        $engine = $resolver->resolve('blade');
        $resolver->register('blade', static fn () => new ViewEngineDecorator($engine));

        $source = $this->compiledPath . '/example.blade.php';
        $view = $this->app->make('blade.compiler')->getCompiledPath($source);
        $factory = $this->app->make('view');
        file_put_contents($source, 'first');
        touch($source, time() - 10);
        $this->assertSame('first', $factory->file($source)->render());
        $this->assertSame('first', $factory->file($source)->render());
        file_put_contents($source, 'second');

        $exception = new RuntimeException('deletion failed');
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('glob')->with($this->compiledPath . '/*')->returns([$view]);
        $files->expects('isDirectory')->with($view)->returns(false);
        $files->expects('delete')->with($view)->throws($exception);
        $this->app->instance(Filesystem::class, $files);

        $caught = null;

        try {
            (void) $this->artisan('view:clear');
        } catch (RuntimeException $throwable) {
            $caught = $throwable;
        }

        $this->assertSame($exception, $caught);
        $this->assertSame('second', $factory->file($source)->render());
    }

    public function testViewClearCommandAcceptsConcurrentDisappearance(): void
    {
        $view = $this->compiledPath . '/view.php';
        $files = Double::for(Filesystem::class)->strict();
        $files->expects('glob')
            ->with($this->compiledPath . '/*')
            ->returns([$view]);
        $files->expects('isDirectory')->with($view)->returns(false);
        $files->expects('delete')->with($view)->returns(false);
        $files->expects('exists')->with($view)->returns(false);
        $this->app->instance(Filesystem::class, $files);

        $this->artisan('view:clear')
            ->assertOutputContains('Compiled views cleared successfully.')
            ->assertSuccessful();
    }
}

class ViewClearInlineComponent extends Component
{
    public function render(): Closure
    {
        return static fn (): RawTemplate => new RawTemplate('View clear');
    }
}

class ViewClearRawTemplateComponent extends Component
{
    public function render(): RawTemplate
    {
        return new RawTemplate('Raw view clear');
    }
}
