<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Exceptions;

use Hypervel\Contracts\Foundation\ExceptionRenderer;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Events\Dispatcher;
use Hypervel\Foundation\Exceptions\Renderer\Renderer;
use Hypervel\Foundation\Providers\FoundationServiceProvider;
use Hypervel\Routing\Router;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use RuntimeException;
use Throwable;

class RendererTest extends TestCase
{
    /**
     * Define the test routes.
     */
    protected function defineRoutes(Router $router): void
    {
        $router->get('failed', fn (): never => throw new RuntimeException('Bad route!'));
        $router->get('failed-with-previous', function (): never {
            throw new RuntimeException(
                'First exception',
                previous: new RuntimeException(
                    'Second exception',
                    previous: new RuntimeException(
                        'Third exception'
                    )
                )
            );
        });
    }

    #[WithConfig('app.debug', true)]
    public function testItCanRenderExceptionPage(): void
    {
        $this->assertTrue($this->app->bound(Renderer::class));

        $this->get('/failed?token=hiddenquery&category=books', [
            'Authorization' => 'Bearer hiddentoken',
            'Referer' => 'https://example.org/?code=hiddenreferer',
        ])
            ->assertInternalServerError()
            ->assertSee('RuntimeException')
            ->assertSee('Bad route!')
            ->assertSee('category=books')
            ->assertSee('token=REDACTED')
            ->assertDontSee('hiddenquery')
            ->assertDontSee('hiddentoken')
            ->assertDontSee('hiddenreferer');
    }

    #[WithConfig('app.debug', false)]
    public function testItCanRenderExceptionPageUsingSymfonyIfRendererIsNotDefined(): void
    {
        config(['app.debug' => true]);

        $this->assertFalse($this->app->bound(Renderer::class));

        $this->get('/failed')
            ->assertInternalServerError()
            ->assertSee('RuntimeException')
            ->assertSee('Bad route!');
    }

    #[WithConfig('app.debug', true)]
    public function testItCanRenderExceptionPageWithRendererWhenDebugEnabled(): void
    {
        $this->app->singleton(ExceptionRenderer::class, function (): ExceptionRenderer {
            return new class implements ExceptionRenderer {
                /**
                 * Render the exception as HTML.
                 */
                public function render(Throwable $throwable): string
                {
                    return 'Custom Exception Renderer: ' . $throwable->getMessage();
                }
            };
        });

        $this->assertTrue($this->app->bound(ExceptionRenderer::class));

        $this->get('/failed')
            ->assertInternalServerError()
            ->assertSee('Custom Exception Renderer: Bad route!');
    }

    #[WithConfig('app.debug', false)]
    public function testItDoesNotRenderExceptionPageWithRendererWhenDebugDisabled(): void
    {
        $this->app->singleton(ExceptionRenderer::class, function (): ExceptionRenderer {
            return new class implements ExceptionRenderer {
                /**
                 * Render the exception as HTML.
                 */
                public function render(Throwable $throwable): string
                {
                    return 'Custom Exception Renderer: ' . $throwable->getMessage();
                }
            };
        });

        $this->assertTrue($this->app->bound(ExceptionRenderer::class));

        $this->get('/failed')
            ->assertInternalServerError()
            ->assertDontSee('Custom Exception Renderer: Bad route!');
    }

    #[WithConfig('app.debug', false)]
    public function testItDoesNotRegisterListenersWhenDebugDisabled(): void
    {
        $this->app->forgetInstance(ExceptionRenderer::class);
        $this->assertFalse($this->app->bound(ExceptionRenderer::class));

        $events = new Dispatcher;
        $this->app->instance('events', $events);

        $provider = $this->app->getProvider(FoundationServiceProvider::class);
        $provider->boot();

        $this->assertFalse($events->hasListeners(QueryExecuted::class));
    }

    #[WithConfig('app.debug', true)]
    public function testItDoesNotRegisterListenersWhenRendererBound(): void
    {
        $this->app->singleton(ExceptionRenderer::class, function (): ExceptionRenderer {
            return new class implements ExceptionRenderer {
                /**
                 * Render the exception as HTML.
                 */
                public function render(Throwable $throwable): string
                {
                    return 'Custom Exception Renderer: ' . $throwable->getMessage();
                }
            };
        });

        $this->assertTrue($this->app->bound(ExceptionRenderer::class));

        $events = new Dispatcher;
        $this->app->instance('events', $events);

        $provider = $this->app->getProvider(FoundationServiceProvider::class);
        $provider->boot();

        $this->assertFalse($events->hasListeners(QueryExecuted::class));
    }

    #[WithConfig('app.debug', true)]
    public function testItRegistersListenersWhenRendererNotBound(): void
    {
        $this->app->forgetInstance(ExceptionRenderer::class);
        $this->assertFalse($this->app->bound(ExceptionRenderer::class));

        $events = new Dispatcher;
        $this->app->instance('events', $events);

        $provider = $this->app->getProvider(FoundationServiceProvider::class);
        $provider->boot();

        $this->assertTrue($events->hasListeners(QueryExecuted::class));
    }

    #[WithConfig('app.debug', true)]
    public function testItRendersPreviousExceptions(): void
    {
        $this->assertTrue($this->app->bound(Renderer::class));

        $this->get('/failed-with-previous')
            ->assertInternalServerError()
            ->assertSeeInOrder([
                'RuntimeException',
                'First exception',
                'Previous exceptions',
                'Second exception',
                'Third exception',
            ]);
    }

    #[WithConfig('app.debug', true)]
    public function testItFallsBackToSymfonyWhenRendererThrows(): void
    {
        // Replace the Renderer with one that always throws
        $this->app->singleton(Renderer::class, function (): object {
            return new class {
                /**
                 * Fail while rendering the exception.
                 */
                public function render(): never
                {
                    throw new RuntimeException('Renderer broke');
                }
            };
        });

        // The Handler's catch block falls back to Symfony's HtmlErrorRenderer,
        // rendering the Renderer's own exception (not the original route exception)
        $this->get('/failed')
            ->assertInternalServerError()
            ->assertSee('Renderer broke');
    }
}
