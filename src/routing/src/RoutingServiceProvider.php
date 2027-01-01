<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use GuzzleHttp\Psr7\HttpFactory;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Hypervel\Contracts\View\Factory as ViewFactoryContract;
use Hypervel\Http\HttpServiceProvider;
use Hypervel\Routing\Console\ControllerMakeCommand;
use Hypervel\Routing\Console\MiddlewareMakeCommand;
use Hypervel\Routing\Contracts\CallableDispatcher as CallableDispatcherContract;
use Hypervel\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\ServiceProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

use function array_merge;

class RoutingServiceProvider extends ServiceProvider
{
    /**
     * The stateless factory shared by both PSR-7 bindings.
     */
    private ?PsrHttpFactory $psrHttpFactory = null;

    /**
     * Register the service provider.
     */
    public function register(): void
    {
        if ($this->app->runningInConsole()) {
            $this->app->make(ProviderRegistrations::class)->registerStubDirectory(__DIR__ . '/Console/stubs');
        }

        $this->registerRouter();
        $this->registerUrlGenerator();
        $this->registerRedirector();
        $this->registerPsrRequest();
        $this->registerPsrResponse();
        $this->registerResponseFactory();
        $this->registerCallableDispatcher();
        $this->registerControllerDispatcher();
        $this->registerCurrentRouteBinding();

        $this->commands([
            ControllerMakeCommand::class,
            MiddlewareMakeCommand::class,
        ]);
    }

    /**
     * Register the router instance.
     */
    protected function registerRouter(): void
    {
        $this->app->singleton('router', function ($app) {
            return new Router($app->make('events'), $app);
        });
    }

    /**
     * Register the URL generator service.
     */
    protected function registerUrlGenerator(): void
    {
        $this->app->singleton('url', static function (Container $app): UrlGenerator {
            $routes = $app->make('router')->getRoutes();

            // The URL generator needs the route collection that exists on the router.
            // Keep in mind this is an object, so we're passing by references here
            // and all the registered routes will be available to the generator.
            $app->instance('routes', $routes);

            // The generator reads the live request from context. Its fallback lives for the whole worker.
            $config = $app->make('config');
            $fallback = RequestContext::has() ? HttpServiceProvider::createFallbackRequest($config) : $app->make('request');

            return new UrlGenerator($routes, $fallback, $config->nullableString('app.asset_url'));
        });

        $this->app->extend('url', function (UrlGenerator $url, $app) {
            if ($app->make('config')->boolean('app.force_https')) {
                $url->forceHttps();
            }

            $url->setSessionResolver(function () {
                return $this->app->bound('session')
                    ? $this->app->make('session')
                    : null;
            });

            $url->setKeyResolver(function () {
                $config = $this->app->make('config');

                return [$config->string('app.key'), ...$config->array('app.previous_keys')];
            });

            // If the route collection is "rebound", for example, when the routes stay
            // cached for the application, we will need to rebind the routes on the
            // URL generator instance so it has the latest version of the routes.
            $app->rebinding('routes', function ($app, $routes) {
                $app->make('url')->setRoutes($routes);
            });

            return $url;
        });
    }

    /**
     * Register the Redirector service.
     */
    protected function registerRedirector(): void
    {
        $this->app->singleton('redirect', function ($app) {
            $redirector = new Redirector($app->make('url'));

            // If the session is set on the application instance, we'll inject it into
            // the redirector instance. This allows the redirect responses to allow
            // for the quite convenient "with" methods that flash to the session.
            if ($app->bound('session.store')) {
                $redirector->setSession($app->make('session.store'));
            }

            return $redirector;
        });
    }

    /**
     * Register a binding for the PSR-7 request implementation.
     */
    protected function registerPsrRequest(): void
    {
        $this->app->bind(ServerRequestInterface::class, function ($app) {
            $hypervelRequest = $app->make('request');
            $request = $this->psrHttpFactory()->createRequest($hypervelRequest);

            if ($hypervelRequest->getContentTypeFormat() !== 'json' && $hypervelRequest->request->count() === 0) {
                return $request;
            }

            return $request->withParsedBody(
                // @phpstan-ignore argument.type (the bridge builds the parsed body from the request's input array)
                array_merge($request->getParsedBody() ?? [], $hypervelRequest->getPayload()->all())
            );
        });
    }

    /**
     * Register a binding for the PSR-7 response implementation.
     */
    protected function registerPsrResponse(): void
    {
        $this->app->bind(ResponseInterface::class, fn (): ResponseInterface => $this->psrHttpFactory()->createResponse(new Response));
    }

    /**
     * Get the PSR-7 message factory.
     */
    private function psrHttpFactory(): PsrHttpFactory
    {
        if ($this->psrHttpFactory === null) {
            // Use Guzzle streams so upload reads don't capture warnings from other coroutines.
            $factory = new HttpFactory;
            $this->psrHttpFactory = new PsrHttpFactory($factory, $factory, $factory, $factory);
        }

        return $this->psrHttpFactory;
    }

    /**
     * Register the response factory implementation.
     */
    protected function registerResponseFactory(): void
    {
        $this->app->singleton(ResponseFactoryContract::class, function ($app) {
            return new ResponseFactory(
                $app->make(ViewFactoryContract::class),
                $app->make('redirect')
            );
        });
    }

    /**
     * Register the callable dispatcher.
     */
    protected function registerCallableDispatcher(): void
    {
        $this->app->singleton(CallableDispatcherContract::class, function ($app) {
            return new CallableDispatcher($app);
        });
    }

    /**
     * Register the controller dispatcher.
     */
    protected function registerControllerDispatcher(): void
    {
        $this->app->singleton(ControllerDispatcherContract::class, function ($app) {
            return new ControllerDispatcher($app);
        });
    }

    /**
     * Register a coroutine-safe binding for the current Route.
     *
     * An instance() binding would share the route across concurrent requests.
     * Instead, we register a bind() factory that reads the current route from the
     * Router (which stores it in coroutine-local Context). Same pattern as the
     * request binding in HttpServiceProvider.
     */
    protected function registerCurrentRouteBinding(): void
    {
        $this->app->bind(Route::class, function ($app) {
            return $app->make('router')->current();
        });
    }
}
