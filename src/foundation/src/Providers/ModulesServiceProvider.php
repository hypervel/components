<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Providers;

use Hypervel\Foundation\Configuration\Routing;
use Hypervel\Routing\Router;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\ServiceProvider;
use Hypervel\View\Compilers\BladeCompiler;
use LogicException;

use function basename;
use function Hypervel\Filesystem\glob_paths;
use function Hypervel\Filesystem\glob_quote;
use function is_dir;
use function is_file;

class ModulesServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @throws LogicException
     */
    public function register(): void
    {
        if ($this->app->configurationIsCached()) {
            return;
        }

        $owners = [];

        foreach ($this->app->make(ModuleRegistry::class)->enabled() as $module) {
            foreach (glob_paths(glob_quote($module->path('config')) . '/*.php') as $file) {
                $key = basename($file, '.php');

                if (isset($owners[$key])) {
                    throw new LogicException(
                        "The modules [{$owners[$key]}] and [{$module->name}] both have a [config/{$key}.php] file. Configuration file names must be unique across modules."
                    );
                }

                $owners[$key] = $module->name;

                $this->mergeConfigFrom($file, $key);
            }
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $modules = $this->app->make(ModuleRegistry::class)->enabled();

        foreach ($modules as $module) {
            $this->registerResources($module);
        }

        $this->registerChannels($modules);
        $this->registerRoutes($modules);
    }

    /**
     * Register a module's views, Blade components, translations and migrations.
     *
     * These are registered on the view factory, Blade compiler, translator and
     * migrator that every request in the worker shares.
     */
    #[BootOnly]
    public function registerResources(Module $module): void
    {
        if (is_dir($path = $module->path('resources/views'))) {
            $this->loadViewsFrom($path, $module->name);
        }

        if (is_dir($module->sourcePath('View/Components'))) {
            $this->callAfterResolving('blade.compiler', static function (BladeCompiler $blade) use ($module): void {
                $blade->componentNamespace($module->namespace() . 'View\Components', $module->name);
            });
        }

        if (is_dir($path = $module->path('lang'))) {
            $this->loadTranslationsFrom($path, $module->name);
            $this->loadJsonTranslationsFrom($path);
        }

        if (is_dir($path = $module->path('database/migrations'))) {
            $this->loadMigrationsFrom($path);
        }
    }

    /**
     * Load the modules' broadcast channel files.
     *
     * @param array<string, Module> $modules
     */
    protected function registerChannels(array $modules): void
    {
        $channels = [];

        foreach ($modules as $module) {
            if (is_file($path = $module->path('routes/channels.php'))) {
                $channels[] = $path;
            }
        }

        if ($channels === []) {
            return;
        }

        $this->app->booted(static function () use ($channels): void {
            foreach ($channels as $path) {
                require $path;
            }
        });
    }

    /**
     * Load the modules' web and API route files.
     *
     * The routes are loaded just before the application's own, so every provider
     * has booted by then and an application catch-all route cannot shadow them.
     *
     * @param array<string, Module> $modules
     */
    protected function registerRoutes(array $modules): void
    {
        $api = [];
        $web = [];

        foreach ($modules as $module) {
            if (is_file($path = $module->path('routes/api.php'))) {
                $api[$module->name] = $path;
            }

            if (is_file($path = $module->path('routes/web.php'))) {
                $web[$module->name] = $path;
            }
        }

        if ($api === [] && $web === []) {
            return;
        }

        $routing = $this->app->make(Routing::class);
        $routing->beforeLoadingRoutes(static function (Router $router) use ($api, $web, $routing): void {
            foreach ($api as $name => $path) {
                $router->group([
                    'middleware' => 'api',
                    'prefix' => $routing->apiPrefix,
                    '_module' => $name,
                ], $path);
            }

            foreach ($web as $name => $path) {
                $router->group([
                    'middleware' => 'web',
                    '_module' => $name,
                ], $path);
            }
        });
    }
}
