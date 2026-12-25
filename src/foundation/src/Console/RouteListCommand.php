<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Closure;
use Hypervel\Console\Command;
use Hypervel\Console\Concerns\InteractsWithModules;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Routing\Route;
use Hypervel\Routing\Router;
use Hypervel\Routing\ViewController;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

use function array_keys;
use function array_map;
use function array_merge;
use function array_push;
use function array_reverse;
use function call_user_func;
use function class_exists;
use function explode;
use function implode;
use function in_array;
use function is_null;
use function is_string;
use function ltrim;
use function max;
use function mb_strimwidth;
use function mb_strlen;
use function mb_strwidth;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtoupper;
use function strtr;
use function substr;

class RouteListCommand extends Command
{
    use InteractsWithModules;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'route:list
                    {--json : Output the route list as JSON}
                    {--method= : Filter the routes by method}
                    {--action= : Filter the routes by action}
                    {--name= : Filter the routes by name}
                    {--domain= : Filter the routes by domain}
                    {--middleware= : Filter the routes by middleware}
                    {--path= : Only show routes matching the given path pattern}
                    {--except-path= : Do not display the routes matching the given path pattern}
                    {--r|reverse : Reverse the ordering of the routes}
                    {--sort=uri : The column (domain, method, uri, name, action, middleware, definition) to sort by}
                    {--except-vendor : Do not display routes defined by vendor packages}
                    {--only-vendor : Only display routes defined by vendor packages}
                    {--M|module= : Only show routes belonging to the given module}';

    /**
     * The console command description.
     */
    protected string $description = 'List all registered routes';

    /**
     * The table headers for the command.
     *
     * @var string[]
     */
    protected array $headers = ['Domain', 'Method', 'URI', 'Name', 'Action', 'Middleware', 'Path'];

    /**
     * The terminal width resolver callback.
     */
    protected static ?Closure $terminalWidthResolver = null;

    /**
     * The verb colors for the command.
     *
     * @var array<string, string>
     */
    protected array $verbColors = [
        'ANY' => 'red',
        'GET' => 'blue',
        'HEAD' => '#6C7280',
        'OPTIONS' => '#6C7280',
        'QUERY' => '#6C7280',
        'POST' => 'yellow',
        'PUT' => 'yellow',
        'PATCH' => 'yellow',
        'DELETE' => 'red',
    ];

    /**
     * Create a new route command instance.
     */
    public function __construct(
        protected Router $router,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->module();

        if (! $this->router->getRoutes()->count()) {
            if ($this->option('json')) {
                $this->output->writeln('[]');
            } else {
                $this->components->error("Your application doesn't have any routes.");
            }

            return;
        }

        if (empty($routes = $this->getRoutes())) {
            if ($this->option('json')) {
                $this->output->writeln('[]');
            } else {
                $this->components->error("Your application doesn't have any routes matching the given criteria.");
            }

            return;
        }

        $this->displayRoutes($routes);
    }

    /**
     * Compile the routes into a displayable format.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function getRoutes(): array
    {
        $module = $this->module();

        $routes = (new Collection($this->router->getRoutes()))
            ->filter(fn (Route $route): bool => $module === null || $this->isModuleRoute($route, $module))
            ->map(fn ($route) => $this->getRouteInformation($route))
            ->filter()
            ->all();

        if (($sort = $this->option('sort')) !== null) {
            $routes = $this->sortRoutes($sort, $routes);
        } else {
            $routes = $this->sortRoutes('uri', $routes);
        }

        if ($this->option('reverse')) {
            $routes = array_reverse($routes);
        }

        return $this->pluckColumns($routes);
    }

    /**
     * Get the route information for a given route.
     *
     * @return null|array<string, mixed>
     */
    protected function getRouteInformation(Route $route): ?array
    {
        return $this->filterRoute([
            'domain' => $route->domain(),
            'method' => implode('|', $route->methods()),
            'uri' => $this->resolveUri($route),
            'name' => $route->getName(),
            'action' => ltrim($route->getActionName(), '\\'),
            'middleware' => $this->getMiddleware($route),
            'path' => $this->getClosurePath($route),
            'vendor' => $this->isVendorRoute($route),
        ]);
    }

    /**
     * Sort the routes by a given element.
     *
     * @param array<int, array<string, mixed>> $routes
     * @return array<int, array<string, mixed>>
     */
    protected function sortRoutes(string $sort, array $routes): array
    {
        if ($sort === 'definition') {
            return $routes;
        }

        if (Str::contains($sort, ',')) {
            $sort = explode(',', $sort);
        }

        return (new Collection($routes))
            ->sortBy($sort)
            ->all();
    }

    /**
     * Remove unnecessary columns from the routes.
     *
     * @param array<int, array<string, mixed>> $routes
     * @return array<int, array<string, mixed>>
     */
    protected function pluckColumns(array $routes): array
    {
        return array_map(function ($route) {
            return Arr::only($route, $this->getColumns());
        }, $routes);
    }

    /**
     * Display the route information on the console.
     *
     * @param array<int, array<string, mixed>> $routes
     */
    protected function displayRoutes(array $routes): void
    {
        $routes = new Collection($routes);

        $this->output->writeln(
            $this->option('json') ? $this->asJson($routes) : $this->forCli($routes),
            $this->option('json') ? OutputInterface::OUTPUT_RAW : OutputInterface::OUTPUT_NORMAL,
        );
    }

    /**
     * Get the URI for the given route, including any binding fields.
     */
    protected function resolveUri(Route $route): string
    {
        $uri = $route->uri();

        foreach ($route->bindingFields() as $parameter => $field) {
            if (! empty($field)) {
                $uri = strtr($uri, [
                    "{{$parameter}}" => "{{$parameter}:{$field}}",
                    "{{$parameter}?}" => "{{$parameter}:{$field}?}",
                ]);
            }
        }

        return $uri;
    }

    /**
     * Get the middleware for the route.
     */
    protected function getMiddleware(Route $route): string
    {
        // Collapsed output must preserve the worker's middleware groups and must
        // not replace the route's cached executable middleware with group names.
        $middleware = $this->output->isVeryVerbose()
            ? $this->router->gatherRouteMiddleware($route)
            : $this->router->resolveMiddlewareWithoutGroups($route->gatherMiddleware(), $route->excludedMiddleware());

        return (new Collection($middleware))
            ->map(fn ($middleware) => $middleware instanceof Closure ? 'Closure' : $middleware)
            ->implode("\n");
    }

    /**
     * Get the file path and line number for a closure-based route.
     *
     * @throws ReflectionException
     */
    protected function getClosurePath(Route $route): ?string
    {
        if (! $route->action['uses'] instanceof Closure) {
            return null;
        }

        $reflection = new ReflectionFunction($route->action['uses']);
        $path = $reflection->getFileName();

        if (! is_string($path)) {
            return null;
        }

        return Str::replaceStart(base_path() . DIRECTORY_SEPARATOR, '', $path) . ':' . $reflection->getStartLine();
    }

    /**
     * Determine if the route has been defined outside of the application.
     */
    protected function isVendorRoute(Route $route): bool
    {
        $path = $this->routeFilePath($route);

        return $path !== null && str_starts_with($path, base_path('vendor') . DIRECTORY_SEPARATOR);
    }

    /**
     * Determine if the route belongs to the given module.
     */
    protected function isModuleRoute(Route $route, Module $module): bool
    {
        if (isset($route->action['_module'])) {
            return $route->action['_module'] === $module->name;
        }

        $path = $this->routeFilePath($route);

        return $path !== null && str_starts_with($path, $module->path() . DIRECTORY_SEPARATOR);
    }

    /**
     * Get the real file path of the controller or closure that defines the route.
     */
    protected function routeFilePath(Route $route): ?string
    {
        if ($route->action['uses'] instanceof Closure) {
            $path = (new ReflectionFunction($route->action['uses']))
                ->getFileName();
        } elseif (is_string($route->action['uses'])
                  && str_contains($route->action['uses'], 'SerializableClosure')) {
            return null;
        } elseif (is_string($route->action['uses'])) {
            if ($this->isFrameworkController($route)) {
                return null;
            }

            // @phpstan-ignore argument.type (reflection checks the controller name)
            $path = (new ReflectionClass($route->getControllerClass()))
                ->getFileName();
        } else {
            return null;
        }

        return is_string($path) ? $path : null;
    }

    /**
     * Determine if the route uses a framework controller.
     */
    protected function isFrameworkController(Route $route): bool
    {
        return in_array($route->getControllerClass(), [
            '\Hypervel\Routing\RedirectController',
            '\Hypervel\Routing\ViewController',
        ], true);
    }

    /**
     * Filter the route by URI and / or name.
     *
     * @param array<string, mixed> $route
     * @return null|array<string, mixed>
     */
    protected function filterRoute(array $route): ?array
    {
        if (($this->option('name') && ! Str::contains((string) $route['name'], $this->option('name')))
            || ($this->option('action') && isset($route['action']) && is_string($route['action']) && ! Str::contains($route['action'], $this->option('action')))
            || ($this->option('path') && ! Str::contains($route['uri'], $this->option('path')))
            || ($this->option('method') && ! Str::contains($route['method'], strtoupper($this->option('method'))))
            || ($this->option('domain') && ! Str::contains((string) $route['domain'], $this->option('domain')))
            || ($this->option('middleware') && ! Str::contains($route['middleware'], $this->option('middleware')))
            || ($this->option('except-vendor') && $route['vendor'])
            || ($this->option('only-vendor') && ! $route['vendor'])) {
            return null;
        }

        if ($this->option('except-path')) {
            foreach (explode(',', $this->option('except-path')) as $path) {
                if (str_contains($route['uri'], $path)) {
                    return null;
                }
            }
        }

        return $route;
    }

    /**
     * Get the table headers for the visible columns.
     *
     * @return array<int, string>
     */
    protected function getHeaders(): array
    {
        return Arr::only($this->headers, array_keys($this->getColumns()));
    }

    /**
     * Get the column names to show (lowercase table headers).
     *
     * @return array<int, string>
     */
    protected function getColumns(): array
    {
        return array_map(strtolower(...), $this->headers);
    }

    /**
     * Parse the column list.
     *
     * @param array<int, string> $columns
     * @return list<string>
     */
    protected function parseColumns(array $columns): array
    {
        $results = [];

        foreach ($columns as $column) {
            if (str_contains($column, ',')) {
                array_push($results, ...explode(',', $column));
            } else {
                $results[] = $column;
            }
        }

        return array_map(strtolower(...), $results);
    }

    /**
     * Convert the given routes to JSON.
     *
     * @param Collection<int, array<string, mixed>> $routes
     */
    protected function asJson(Collection $routes): string
    {
        return $routes
            ->map(function ($route) {
                $route['middleware'] = empty($route['middleware']) ? [] : explode("\n", $route['middleware']);

                return $route;
            })
            ->values()
            ->toJson();
    }

    /**
     * Convert the given routes to regular CLI output.
     *
     * @param Collection<int, array<string, mixed>> $routes
     * @return array<int, string>
     */
    protected function forCli(Collection $routes): array
    {
        $routes = $routes->map(
            fn ($route) => array_merge($route, [
                'action' => $this->formatActionForCli($route),
                'method' => $route['method'] === implode('|', Router::$verbs) ? 'ANY' : $route['method'],
                'uri' => $route['domain'] ? ($route['domain'] . '/' . ltrim($route['uri'], '/')) : $route['uri'],
            ]),
        );

        $maxMethod = mb_strlen($routes->max('method'));

        $terminalWidth = static::getTerminalWidth();

        $routeCount = $this->determineRouteCountOutput($routes, $terminalWidth);

        return $routes->map(function ($route) use ($maxMethod, $terminalWidth) {
            [
                'action' => $action,
                'domain' => $domain,
                'method' => $method,
                'middleware' => $middleware,
                'uri' => $uri,
            ] = $route;

            $middleware = (new Stringable($middleware))->explode("\n")->filter()->whenNotEmpty(
                fn ($collection) => $collection->map(
                    fn ($middleware) => sprintf('         %s⇂ %s', str_repeat(' ', $maxMethod), $middleware)
                )
            )->implode("\n");

            $spaces = str_repeat(' ', max($maxMethod + 6 - mb_strlen($method), 0));
            $prefixWidth = mb_strwidth($method . $spaces . $uri);
            $contentWidth = $prefixWidth + mb_strwidth($action ?? '');
            $dots = str_repeat('.', max(
                $terminalWidth - $contentWidth - 6 - ($action ? 1 : 0),
                0
            ));

            $dots = empty($dots) ? $dots : " {$dots}";

            if ($action && ! $this->output->isVerbose() && $contentWidth + strlen($dots) > ($terminalWidth - 6)) {
                $availableWidth = max(0, $terminalWidth - 7 - $prefixWidth - strlen($dots));
                $action = mb_strimwidth($action, 0, $availableWidth) . '…';
            }

            $method = (new Stringable($method))->explode('|')->map(
                fn ($method) => sprintf('<fg=%s>%s</>', $this->verbColors[$method] ?? 'default', $method),
            )->implode('<fg=#6C7280>|</>');

            return [sprintf(
                '  <fg=white;options=bold>%s</> %s<fg=white>%s</><fg=#6C7280>%s %s</>',
                $method,
                $spaces,
                preg_replace('#({[^}]+})#', '<fg=yellow>$1</>', $uri),
                $dots,
                str_replace('   ', ' › ', $action ?? ''),
            ), $this->output->isVerbose() && ! empty($middleware) ? "<fg=#6C7280>{$middleware}</>" : null];
        })
            ->flatten()
            ->filter()
            ->prepend('')
            ->push('')->push($routeCount)->push('')
            ->all();
    }

    /**
     * Get the formatted action for display on the CLI.
     *
     * @param array<string, mixed> $route
     */
    protected function formatActionForCli(array $route): ?string
    {
        ['action' => $action, 'name' => $name] = $route;

        if ($action === 'Closure' || $action === ViewController::class) {
            $path = $route['path'] ?? null;

            if ($name && $path) {
                return $name . '   ' . $path;
            }

            return $name ?? $path;
        }

        $name = $name ? "{$name}   " : null;

        $rootControllerNamespace = $this->hypervel->make(UrlGenerator::class)->getRootControllerNamespace()
            ?? ($this->hypervel->getNamespace() . 'Http\Controllers');

        if (str_starts_with($action, $rootControllerNamespace)) {
            return $name . substr($action, mb_strlen($rootControllerNamespace) + 1);
        }

        $actionClass = explode('@', $action)[0];

        $path = class_exists($actionClass)
            ? (new ReflectionClass($actionClass))->getFilename()
            : false;

        if (is_string($path) && str_starts_with($path, base_path('vendor') . DIRECTORY_SEPARATOR)) {
            $actionCollection = (new Stringable($action))->explode('\\');

            return $name . $actionCollection->take(2)->implode('\\') . '   ' . $actionCollection->last();
        }

        return $name . $action;
    }

    /**
     * Determine and return the output for displaying the number of routes in the CLI output.
     *
     * @param Collection<int, array<string, mixed>> $routes
     */
    protected function determineRouteCountOutput(Collection $routes, int $terminalWidth): string
    {
        $routeCountText = 'Showing [' . $routes->count() . '] routes';

        $offset = $terminalWidth - mb_strlen($routeCountText) - 2;

        $spaces = str_repeat(' ', $offset);

        return $spaces . '<fg=blue;options=bold>Showing [' . $routes->count() . '] routes</>';
    }

    /**
     * Get the terminal width.
     */
    public static function getTerminalWidth(): int
    {
        return is_null(static::$terminalWidthResolver)
            ? (new Terminal)->getWidth()
            : call_user_func(static::$terminalWidthResolver);
    }

    /**
     * Set a callback that should be used when resolving the terminal width.
     *
     * The resolver persists in a static property for the worker lifetime
     * and affects every subsequent route:list render.
     */
    #[TestsOnly]
    public static function resolveTerminalWidthUsing(?Closure $resolver): void
    {
        static::$terminalWidthResolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$terminalWidthResolver = null;
    }
}
