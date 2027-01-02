<?php

declare(strict_types=1);

namespace Hypervel\Inertia;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Http\Client\Factory as HttpFactory;
use Hypervel\Http\Client\HttpTransport;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Inertia\DevTools\DevTools;
use Hypervel\Inertia\DevTools\DevToolsServiceProvider;
use Hypervel\Inertia\DevTools\SourceLocator;
use Hypervel\Inertia\Ssr\Gateway;
use Hypervel\Inertia\Ssr\HttpGateway;
use Hypervel\Inertia\Support\Header;
use Hypervel\Inertia\Testing\TestResponseMacros;
use Hypervel\Routing\Router;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testing\TestResponse;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\FileViewFinder;
use Hypervel\View\ViewFinderInterface;
use LogicException;

use function array_filter;
use function class_exists;
use function is_dir;

class InertiaServiceProvider extends ServiceProvider
{
    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->app->singleton(
            Gateway::class,
            fn ($app) => $app->make(HttpGateway::class),
        );

        $this->mergeConfigFrom(
            __DIR__ . '/../config/inertia.php',
            'inertia'
        );

        $this->registerBladeComponents();
        $this->registerBladeDirectives();
        $this->registerRedirectMacro();
        $this->registerRequestMacro();
        $this->registerRouterMacro();
        $this->registerTestingMacros();
        $this->registerMiddleware();
        $this->app->register(DevToolsServiceProvider::class);

        $this->app->singleton('inertia.view-finder', function ($app) {
            $config = $app->make('config');

            return new FileViewFinder(
                $app->make('files'),
                $config->array('inertia.pages.paths'),
                $config->array('inertia.pages.extensions'),
            );
        });
    }

    /**
     * Boot the service provider.
     */
    public function boot(HttpFactory $http, Repository $config): void
    {
        $this->registerConsoleCommands();
        $this->registerRedirectMiddleware();
        $this->registerModulePages();

        // Omit nulls to inherit the transport's idle limit and the HTTP client's global timeouts.
        $http->registerConnection(HttpGateway::CONNECTION, array_filter([
            'transport' => $config->enum('inertia.ssr.transport', HttpTransport::class, HttpTransport::Curl),
            'max_idle_handles' => $config->nullableInteger('inertia.ssr.max_idle_handles', null),
            // @phpstan-ignore hypervel.untypedConfigRead (HTTP timeouts may be integer or fractional seconds, or null to inherit global options.)
            'connect_timeout' => $config->get('inertia.ssr.connect_timeout', 2.0),
            // @phpstan-ignore hypervel.untypedConfigRead (HTTP timeouts may be integer or fractional seconds, or null to inherit global options.)
            'timeout' => $config->get('inertia.ssr.timeout', 5.0),
        ], static fn (mixed $value): bool => $value !== null));

        $this->publishes([
            __DIR__ . '/../config/inertia.php' => config_path('inertia.php'),
        ]);
    }

    /**
     * Register enabled modules' page directories as namespaces on the Inertia view finder.
     */
    protected function registerModulePages(): void
    {
        $paths = [];

        foreach ($this->app->make(ModuleRegistry::class)->enabled() as $module) {
            if (is_dir($pagesPath = $module->path('resources/js/pages'))) {
                $paths[$module->name] = $pagesPath;
            }
        }

        if ($paths === []) {
            return;
        }

        $this->callAfterResolving('inertia.view-finder', function (ViewFinderInterface $finder) use ($paths): void {
            foreach ($paths as $name => $path) {
                $finder->addNamespace($name, $path);
            }
        });
    }

    /**
     * Register the global redirect middleware for Inertia requests.
     */
    protected function registerRedirectMiddleware(): void
    {
        $this->callAfterResolving(HttpKernelContract::class, function (HttpKernelContract $kernel) {
            $kernel->pushMiddleware(Middleware\EnsureGetOnRedirect::class);
            $kernel->prependMiddleware(Middleware\EnsureDeferredCallbacksRun::class);
        });
    }

    /**
     * Register Blade components for rendering Inertia head and body content.
     */
    protected function registerBladeComponents(): void
    {
        $this->callAfterResolving('blade.compiler', function (BladeCompiler $blade): void {
            $blade->componentNamespace('Hypervel\Inertia\View\Components', 'inertia');
        });
    }

    /**
     * Register @inertia and @inertiaHead directives for rendering the Inertia
     * root element and SSR head content in Blade templates.
     */
    protected function registerBladeDirectives(): void
    {
        $this->callAfterResolving('blade.compiler', function ($blade) {
            $blade->directive('inertia', [Directive::class, 'compile']);
            $blade->directive('inertiaHead', [Directive::class, 'compileHead']);
        });
    }

    /**
     * Register Artisan commands for managing Inertia middleware creation
     * and server-side rendering operations when running in console mode.
     */
    protected function registerConsoleCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->app->make(ProviderRegistrations::class)->registerStubDirectory(__DIR__ . '/../stubs');

        $this->commands([
            Commands\CreateMiddleware::class,
            Commands\StartSsr::class,
            Commands\StopSsr::class,
            Commands\CheckSsr::class,
        ]);
    }

    /**
     * Add a 'preserveFragment' method to redirect responses that signals
     * the frontend to preserve the URL fragment across the redirect.
     */
    protected function registerRedirectMacro(): void
    {
        RedirectResponse::macro('preserveFragment', function () {
            inertia()->preserveFragment();

            return $this;
        });
    }

    /**
     * Add an 'inertia' method to the Request class that returns true
     * if the current request is an Inertia request.
     */
    protected function registerRequestMacro(): void
    {
        Request::macro('inertia', function () {
            return (bool) $this->header(Header::INERTIA);
        });
    }

    /**
     * Register the router macro.
     */
    protected function registerRouterMacro(): void
    {
        /*
         * @param  array<array-key, mixed>  $props
         */
        Router::macro('inertia', function ($uri, $component, $props = []) {
            $route = $this->match(['GET', 'HEAD'], $uri, '\\' . Controller::class)
                ->defaults('component', $component)
                ->defaults('props', $props);

            if (DevTools::enabled()) {
                $source = app(SourceLocator::class)->captureCallerSource();

                if ($source !== null) {
                    $route->defaults(DevTools::RENDER_SOURCE_KEY, $source);
                }
            }

            return $route;
        });
    }

    /**
     * Register the testing macros.
     *
     * @throws LogicException
     */
    protected function registerTestingMacros(): void
    {
        if (class_exists(TestResponse::class)) {
            TestResponse::mixin(new TestResponseMacros);

            return;
        }

        throw new LogicException('Could not detect TestResponse class.');
    }

    /**
     * Register the middleware aliases.
     */
    protected function registerMiddleware(): void
    {
        $this->app->make('router')->aliasMiddleware(
            'inertia.encrypt',
            EncryptHistoryMiddleware::class
        );
    }
}
