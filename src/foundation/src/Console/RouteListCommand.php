<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Closure;
use Hypervel\Console\Command;
use Hypervel\Console\Concerns\InteractsWithModules;
use Hypervel\Di\Bootstrap\GenerateProxies;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Routing\Route;
use Hypervel\Routing\Router;
use Hypervel\Routing\ViewController;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use ReflectionClass;
use ReflectionFunction;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

use function array_reverse;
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

/**
 * @phpstan-type RouteInformation array{
 *     domain: ?string, method: string, uri: string, name: ?string,
 *     action: string, middleware: string, path: ?string, vendor: bool
 * }
 */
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
     * @var null|(Closure(): int)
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
        $module = $this->module();

        if (! $this->router->getRoutes()->count()) {
            if ($this->option('json')) {
                $this->output->writeln('[]');
            } else {
                $this->components->error("Your application doesn't have any routes.");
            }

            return;
        }

        if (empty($routes = $this->getRoutes($module))) {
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
     * @return array<int, RouteInformation>
     */
    protected function getRoutes(?Module $module): array
    {
        $root = $this->hypervel->projectPath() . '/';
        $vendorDirectory = $this->hypervel->make(PackageManifest::class)->resolvedVendorPath() . '/';

        $routes = (new Collection($this->router->getRoutes()))
            ->map(fn (Route $route) => $this->getRouteInformation($route, $root, $vendorDirectory, $module))
            ->filter()
            ->all();

        $routes = $this->sortRoutes($this->option('sort') ?? 'uri', $routes);

        if ($this->option('reverse')) {
            $routes = array_reverse($routes);
        }

        return $routes;
    }

    /**
     * Get the route information for a given route.
     *
     * @return null|RouteInformation
     */
    protected function getRouteInformation(Route $route, string $root, string $vendorDirectory, ?Module $module): ?array
    {
        $owner = $route->action['_module'] ?? null;
        if ($module !== null && $owner !== null && $owner !== $module->name) {
            return null;
        }

        [$source, $closurePath] = $this->routeSource($route, $root);
        if ($module !== null && $owner === null && ($source === null || ! str_starts_with($source, $module->path() . '/'))) {
            return null;
        }

        return $this->filterRoute([
            'domain' => $route->domain(),
            'method' => implode('|', $route->methods()),
            'uri' => $this->resolveUri($route),
            'name' => $route->getName(),
            'action' => ltrim($route->getActionName(), '\\'),
            'middleware' => $this->getMiddleware($route),
            'path' => $closurePath,
            'vendor' => $source !== null && str_starts_with($source, $vendorDirectory),
        ]);
    }

    /**
     * Sort the routes by a given element.
     *
     * @param array<int, RouteInformation> $routes
     * @return array<int, RouteInformation>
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
     * Display the route information on the console.
     *
     * @param array<int, RouteInformation> $routes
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
     * @return array{?string, ?string} source for filtering and closure location for display
     */
    private function routeSource(Route $route, string $root): array
    {
        $uses = $route->action['uses'];
        $location = null;

        if ($uses instanceof Closure) {
            $reflection = new ReflectionFunction($uses);
            $path = $reflection->getFileName();
            if ($path !== false) {
                $location = Str::replaceStart($root, '', $path) . ':' . $reflection->getStartLine();
            }
        } elseif (is_string($uses) && ! str_contains($uses, 'SerializableClosure') && ! $this->isFrameworkController($route)) {
            // @phpstan-ignore argument.type (reflection checks the controller name)
            $path = (new ReflectionClass($route->getControllerClass()))->getFileName();
        } else {
            return [null, null];
        }

        return [$path === false ? null : (GenerateProxies::proxySources()[$path] ?? $path), $location];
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
     * @param RouteInformation $route
     * @return null|RouteInformation
     */
    protected function filterRoute(array $route): ?array
    {
        if (($this->option('name') && ! Str::contains((string) $route['name'], $this->option('name')))
            || ($this->option('action') && ! Str::contains($route['action'], $this->option('action')))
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
     * Convert the given routes to JSON.
     *
     * @param Collection<int, RouteInformation> $routes
     */
    protected function asJson(Collection $routes): string
    {
        return $routes
            ->map(function ($route) {
                unset($route['vendor']);
                $route['middleware'] = $route['middleware'] === '' ? [] : explode("\n", $route['middleware']);

                return $route;
            })
            ->values()
            ->toJson();
    }

    /**
     * Convert the given routes to regular CLI output.
     *
     * @param Collection<int, RouteInformation> $routes
     * @return array<int, string>
     */
    protected function forCli(Collection $routes): array
    {
        $terminalWidth = static::getTerminalWidth();
        $allMethods = implode('|', Router::$verbs);
        $maxMethod = 0;

        foreach ($routes as $route) {
            $maxMethod = max($maxMethod, strlen($route['method'] === $allMethods ? 'ANY' : $route['method']));
        }

        $verbose = $this->output->isVerbose();
        $middlewareIndent = $verbose ? str_repeat(' ', $maxMethod + 9) : '';
        $lines = [''];

        foreach ($routes as $route) {
            $action = $this->formatActionForCli($route);
            $method = $route['method'] === $allMethods ? 'ANY' : $route['method'];
            $uri = $route['domain'] ? $route['domain'] . '/' . ltrim($route['uri'], '/') : $route['uri'];
            $spaces = str_repeat(' ', $maxMethod + 6 - strlen($method));
            $prefixWidth = mb_strwidth($method . $spaces . $uri);
            $contentWidth = $prefixWidth + mb_strwidth($action ?? '');
            $dots = str_repeat('.', max(
                $terminalWidth - $contentWidth - 6 - ($action ? 1 : 0),
                0
            ));

            $dots = empty($dots) ? $dots : " {$dots}";

            if ($action && ! $verbose && $contentWidth + strlen($dots) > ($terminalWidth - 6)) {
                $availableWidth = max(0, $terminalWidth - 7 - $prefixWidth - strlen($dots));
                $action = mb_strimwidth($action, 0, $availableWidth) . '…';
            }

            $method = (new Stringable($method))->explode('|')->map(
                fn ($method) => sprintf('<fg=%s>%s</>', $this->verbColors[$method] ?? 'default', $method),
            )->implode('<fg=#6C7280>|</>');

            $lines[] = sprintf(
                '  <fg=white;options=bold>%s</> %s<fg=white>%s</><fg=#6C7280>%s %s</>',
                $method,
                $spaces,
                preg_replace('#({[^}]+})#', '<fg=yellow>$1</>', $uri),
                $dots,
                str_replace('   ', ' › ', $action ?? ''),
            );

            if ($verbose && $route['middleware'] !== '') {
                foreach (explode("\n", $route['middleware']) as $middleware) {
                    $lines[] = "<fg=#6C7280>{$middlewareIndent}⇂ {$middleware}</>";
                }
            }
        }

        $lines[] = '';
        $lines[] = $this->determineRouteCountOutput($routes, $terminalWidth);
        $lines[] = '';

        return $lines;
    }

    /**
     * Get the formatted action for display on the CLI.
     *
     * @param RouteInformation $route
     */
    protected function formatActionForCli(array $route): ?string
    {
        ['action' => $action, 'name' => $name] = $route;

        if ($action === 'Closure' || $action === ViewController::class) {
            $path = $route['path'];

            if ($name && $path) {
                return $name . '   ' . $path;
            }

            return $name ?? $path;
        }

        $name = $name ? "{$name}   " : null;

        $rootControllerNamespace = $this->hypervel->getNamespace() . 'Http\Controllers\\';

        if (str_starts_with($action, $rootControllerNamespace)) {
            return $name . substr($action, strlen($rootControllerNamespace));
        }

        if ($route['vendor']) {
            $actionCollection = (new Stringable($action))->explode('\\');

            return $name . $actionCollection->take(2)->implode('\\') . '   ' . $actionCollection->last();
        }

        return $name . $action;
    }

    /**
     * Determine and return the output for displaying the number of routes in the CLI output.
     *
     * @param Collection<int, RouteInformation> $routes
     */
    protected function determineRouteCountOutput(Collection $routes, int $terminalWidth): string
    {
        $routeCountText = 'Showing [' . $routes->count() . '] routes';

        $spaces = str_repeat(' ', max(0, $terminalWidth - mb_strlen($routeCountText) - 2));

        return $spaces . "<fg=blue;options=bold>{$routeCountText}</>";
    }

    /**
     * Get the terminal width.
     */
    public static function getTerminalWidth(): int
    {
        return is_null(static::$terminalWidthResolver)
            ? (new Terminal)->getWidth()
            : (static::$terminalWidthResolver)();
    }

    /**
     * Set a callback that should be used when resolving the terminal width.
     *
     * The resolver persists in a static property for the worker lifetime
     * and affects every subsequent route:list render.
     *
     * @param null|(Closure(): int) $resolver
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
