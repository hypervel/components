<?php

declare(strict_types=1);

namespace Hypervel\Http;

use Http\Discovery\ClassDiscovery;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Core\Events\BeforeServerFork;
use Hypervel\Core\Events\OnWorkerExit;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\Guzzle\CoroutineTaskQueue;
use Hypervel\Http\Discovery\GuzzlePsr18Strategy;
use Hypervel\Support\ServiceProvider;

use function class_exists;
use function in_array;

class HttpServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        CoroutineTaskQueue::install();

        $this->registerPsr18Discovery();
        $this->registerRequestFactory();
        $this->registerClientEventRebindHandler();
    }

    /**
     * Bootstrap the service provider.
     */
    public function boot(): void
    {
        $events = $this->app->make('events');

        $events->listen(BeforeServerFork::class, function (): void {
            // The framework leaves Factory unbound, so a resolved concrete
            // identifies the auto-singleton that would cross the fork.
            if ($this->app->resolved(Factory::class)) {
                $this->app->make(Factory::class)->forgetConnectionHandlers();
            }
        });

        $events->listen(OnWorkerExit::class, function (): void {
            if ($this->app->resolved(Factory::class)) {
                $this->app->make(Factory::class)->forgetSwooleHandlers();
            }
        });
    }

    /**
     * Register Guzzle as the preferred PSR-18 client for auto-discovery.
     *
     * Symfony's CurlHttpClient uses a shared CurlMultiHandle that is unsafe
     * when reused across Swoole coroutines. This ensures any package using
     * PSR-18 auto-discovery gets Guzzle instead.
     */
    protected function registerPsr18Discovery(): void
    {
        if (! class_exists(ClassDiscovery::class)) {
            return;
        }

        if (! in_array(GuzzlePsr18Strategy::class, [...ClassDiscovery::getStrategies()], true)) {
            ClassDiscovery::prependStrategy(GuzzlePsr18Strategy::class);
        }
    }

    /**
     * Register the request factory.
     *
     * Uses bind() (not singleton) so every resolution call goes through
     * RequestContext, which is coroutine-local. This ensures app('request'),
     * the request() helper, and any DI resolution of Hypervel\Http\Request
     * all return the coroutine-local request stored by the adapter's
     * RequestContext::set($request).
     *
     * Falls back to a default request when no request exists in context
     * (console commands, early bootstrap, test setup before HTTP dispatch).
     */
    protected function registerRequestFactory(): void
    {
        $this->app->bind('request', static function (Container $app): Request {
            return RequestContext::getOrNull() ?? self::createFallbackRequest($app->make('config'));
        });
    }

    /**
     * Create a request for use outside an HTTP request.
     *
     * @internal
     */
    public static function createFallbackRequest(Repository $config): Request
    {
        return Request::create($config->nullableString('app.url', null) ?? 'http://localhost');
    }

    /**
     * Pass a replaced event dispatcher, such as an event fake, to the resolved HTTP client factory.
     */
    protected function registerClientEventRebindHandler(): void
    {
        $this->app->rebinding('events', function (Container $container, Dispatcher $events): void {
            if ($container->resolved(Factory::class)) {
                $container->make(Factory::class)->setDispatcher($events);
            }
        });
    }
}
