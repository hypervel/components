<?php

declare(strict_types=1);

namespace Hypervel\Permission;

use Composer\InstalledVersions;
use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Access\Gate as GateContract;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Redis\RedisUsage;
use Hypervel\Contracts\Redis\ReportsRedisUsage;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Foundation\Console\AboutCommand;
use Hypervel\Permission\Commands\AssignRoleCommand;
use Hypervel\Permission\Commands\CacheResetCommand;
use Hypervel\Permission\Commands\CreatePermissionCommand;
use Hypervel\Permission\Commands\CreateRoleCommand;
use Hypervel\Permission\Commands\ShowCommand;
use Hypervel\Permission\Commands\UpgradeForTeamsCommand;
use Hypervel\Permission\Contracts\Permission as PermissionContract;
use Hypervel\Permission\Contracts\Role as RoleContract;
use Hypervel\Permission\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Permission\Middleware\PermissionMiddleware;
use Hypervel\Permission\Middleware\RoleMiddleware;
use Hypervel\Permission\Middleware\RoleOrPermissionMiddleware;
use Hypervel\Routing\Route;
use Hypervel\Routing\Router;
use Hypervel\Routing\RouteRegistrar;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\ServiceProvider;
use Hypervel\Tenancy\Contracts\TenantCacheInvalidator;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\View\Compilers\BladeCompiler;

use function array_map;
use function func_get_args;
use function Hypervel\Support\enum_value;
use function implode;

class PermissionServiceProvider extends ServiceProvider implements ReportsRedisUsage
{
    /**
     * Register any package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/permission.php', 'permission');

        $configureTenancy = function (): void {
            if (PermissionRegistrar::usesTenantIntegration() || ! $this->app->bound(TenancyManager::class)) {
                return;
            }

            $this->app->make(TenancyIntegration::class)->register();
        };

        if ($this->app->isBooted()) {
            $configureTenancy();
        } else {
            $this->app->registered($configureTenancy);
            $this->app->booting($configureTenancy);
        }

        $this->registerModelBindings();

        $this->commands([
            AssignRoleCommand::class,
            CacheResetCommand::class,
            CreatePermissionCommand::class,
            CreateRoleCommand::class,
            ShowCommand::class,
            UpgradeForTeamsCommand::class,
        ]);
    }

    /**
     * Bootstrap any package services.
     */
    public function boot(): void
    {
        $this->registerPublishing();
        $this->registerMacroHelpers();
        $this->registerMiddleware();
        $this->registerBladeExtensions();
        $this->registerGateHook();
        $this->registerAbout();

        if ($this->app->bound(TenancyManager::class)) {
            $this->app->make(TenancyIntegration::class)->boot();
            $this->app->tag([TenancyIntegration::class], TenantCacheInvalidator::TAG);
        }
    }

    public function reportRedisUsage(RedisUsage $usage): void
    {
        $configured = $this->app->make(Configured::class);
        $usage->cacheStore($configured->string('permission.cache.store'));
    }

    /**
     * Wrap a Blade authorization check.
     */
    public static function bladeMethodWrapper(string $method, mixed $role, ?string $guard = null): bool
    {
        $user = Container::getInstance()->make(AuthFactory::class)->guard(Guard::normalizeName($guard))->user();

        return $user !== null && $user->{$method}($role);
    }

    /**
     * Register package publishing.
     */
    protected function registerPublishing(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__ . '/../config/permission.php' => config_path('permission.php'),
        ], 'permission-config');

        $this->publishesMigrations([
            __DIR__ . '/../database/migrations/2025_07_02_000000_create_permission_tables.php' => database_path('migrations/2025_07_02_000000_create_permission_tables.php'),
        ], 'permission-migrations');
    }

    /**
     * Register Blade directives.
     */
    protected function registerBladeExtensions(): void
    {
        $this->callAfterResolving('blade.compiler', function (BladeCompiler $bladeCompiler): void {
            $bladeMethodWrapper = static::bladeMethodWrapper(...);

            // permission checks
            $bladeCompiler->if('haspermission', fn () => $bladeMethodWrapper('checkPermissionTo', ...func_get_args()));

            // role checks
            $bladeCompiler->if('role', fn () => $bladeMethodWrapper('hasRole', ...func_get_args()));
            $bladeCompiler->if('hasrole', fn () => $bladeMethodWrapper('hasRole', ...func_get_args()));
            $bladeCompiler->if('hasanyrole', fn () => $bladeMethodWrapper('hasAnyRole', ...func_get_args()));
            $bladeCompiler->if('hasallroles', fn () => $bladeMethodWrapper('hasAllRoles', ...func_get_args()));
            $bladeCompiler->if('hasexactroles', fn () => $bladeMethodWrapper('hasExactRoles', ...func_get_args()));
            $bladeCompiler->directive('endunlessrole', fn () => '<?php endif; ?>');
        });
    }

    /**
     * Register model contract bindings.
     */
    protected function registerModelBindings(): void
    {
        $this->app->bind(PermissionContract::class, fn ($app) => $app->make(
            $app->make('config')->string('permission.models.permission')
        ));

        $this->app->bind(RoleContract::class, fn ($app) => $app->make(
            $app->make('config')->string('permission.models.role')
        ));
    }

    /**
     * Register route macros.
     */
    protected function registerMacroHelpers(): void
    {
        Route::macro('role', function (mixed $roles = []): Route {
            $roles = Arr::wrap($roles);
            $roles = array_map(enum_value(...), $roles);

            /** @var Route $this */
            return $this->middleware('role:' . implode('|', $roles));
        });

        Route::macro('permission', function (mixed $permissions = []): Route {
            $permissions = Arr::wrap($permissions);
            $permissions = array_map(enum_value(...), $permissions);

            /** @var Route $this */
            return $this->middleware('permission:' . implode('|', $permissions));
        });

        Route::macro('roleOrPermission', function (mixed $rolesOrPermissions = []): Route {
            $rolesOrPermissions = Arr::wrap($rolesOrPermissions);
            $rolesOrPermissions = array_map(enum_value(...), $rolesOrPermissions);

            /** @var Route $this */
            return $this->middleware('role_or_permission:' . implode('|', $rolesOrPermissions));
        });

        RouteRegistrar::macro('role', function (mixed $roles = []): RouteRegistrar {
            $roles = Arr::wrap($roles);
            $roles = array_map(enum_value(...), $roles);

            /** @var RouteRegistrar $this */
            return $this->middleware([...($this->attributes['middleware'] ?? []), 'role:' . implode('|', $roles)]);
        });

        RouteRegistrar::macro('permission', function (mixed $permissions = []): RouteRegistrar {
            $permissions = Arr::wrap($permissions);
            $permissions = array_map(enum_value(...), $permissions);

            /** @var RouteRegistrar $this */
            return $this->middleware([...($this->attributes['middleware'] ?? []), 'permission:' . implode('|', $permissions)]);
        });

        RouteRegistrar::macro('roleOrPermission', function (mixed $rolesOrPermissions = []): RouteRegistrar {
            $rolesOrPermissions = Arr::wrap($rolesOrPermissions);
            $rolesOrPermissions = array_map(enum_value(...), $rolesOrPermissions);

            /** @var RouteRegistrar $this */
            return $this->middleware([...($this->attributes['middleware'] ?? []), 'role_or_permission:' . implode('|', $rolesOrPermissions)]);
        });

        Router::macro('role', function (mixed $roles = []): RouteRegistrar {
            $roles = Arr::wrap($roles);
            $roles = array_map(enum_value(...), $roles);

            /** @var Router $this */
            return $this->middleware('role:' . implode('|', $roles));
        });

        Router::macro('permission', function (mixed $permissions = []): RouteRegistrar {
            $permissions = Arr::wrap($permissions);
            $permissions = array_map(enum_value(...), $permissions);

            /** @var Router $this */
            return $this->middleware('permission:' . implode('|', $permissions));
        });

        Router::macro('roleOrPermission', function (mixed $rolesOrPermissions = []): RouteRegistrar {
            $rolesOrPermissions = Arr::wrap($rolesOrPermissions);
            $rolesOrPermissions = array_map(enum_value(...), $rolesOrPermissions);

            /** @var Router $this */
            return $this->middleware('role_or_permission:' . implode('|', $rolesOrPermissions));
        });

        Route::macro('canAny', function (mixed $permissions = []): Route {
            /** @var Route $this */
            return $this->permission($permissions);
        });

        Route::macro('canAll', function (mixed $permissions = []): Route {
            foreach (Arr::wrap($permissions) as $permission) {
                /** @var Route $this */
                $this->permission($permission);
            }

            return $this;
        });

        RouteRegistrar::macro('canAny', function (mixed $permissions = []): RouteRegistrar {
            /** @var RouteRegistrar $this */
            return $this->permission($permissions);
        });

        RouteRegistrar::macro('canAll', function (mixed $permissions = []): RouteRegistrar {
            foreach (Arr::wrap($permissions) as $permission) {
                /** @var RouteRegistrar $this */
                $this->permission($permission);
            }

            return $this;
        });

        Router::macro('canAny', function (mixed $permissions = []): RouteRegistrar {
            /** @var Router $this */
            return $this->permission($permissions);
        });

        Router::macro('canAll', function (mixed $permissions = []): RouteRegistrar {
            /** @var Router $this */
            return (new RouteRegistrar($this))->canAll($permissions);
        });
    }

    /**
     * Register middleware aliases.
     */
    protected function registerMiddleware(): void
    {
        $router = $this->app->make('router');

        $router->aliasMiddleware('role', RoleMiddleware::class);
        $router->aliasMiddleware('permission', PermissionMiddleware::class);
        $router->aliasMiddleware('role_or_permission', RoleOrPermissionMiddleware::class);
    }

    /**
     * Register the Gate permission hook.
     */
    protected function registerGateHook(): void
    {
        $this->callAfterResolving(GateContract::class, function (GateContract $gate): void {
            $config = $this->app->make('config');

            if (! $config->boolean('permission.register_permission_check_method')) {
                return;
            }

            $permissionRegistrar = $this->app->make(PermissionRegistrar::class);
            $permissionRegistrar->clearPermissionsCollection();
            $permissionRegistrar->registerPermissions($gate);
        });
    }

    /**
     * Register package information for the about command.
     */
    protected function registerAbout(): void
    {
        $config = $this->app->make('config');

        AboutCommand::add('Hypervel Permissions', static function () use ($config): array {
            $enabledFeatures = Collection::make([
                'Teams' => $config->boolean('permission.teams'),
                'Wildcard-Permissions' => $config->boolean('permission.enable_wildcard_permission'),
                'Passport' => $config->boolean('permission.use_passport_client_credentials'),
            ])
                ->filter()
                ->keys();

            if (PermissionRegistrar::partitioningEnabled()) {
                $enabledFeatures->push('Row Partitioning');
            }

            return [
                'Features Enabled' => $enabledFeatures
                    ->whenEmpty(fn (Collection $collection) => $collection->push('Default'))
                    ->join(', '),
                'Version' => InstalledVersions::isInstalled('hypervel/permission')
                    ? InstalledVersions::getPrettyVersion('hypervel/permission')
                    : null,
            ];
        });
    }
}
