<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Foundation\CachesRoutes;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Contracts\Routing\ResponseFactory;
use Hypervel\Http\Middleware\FrameGuard;
use Hypervel\Http\Middleware\SetCacheHeaders;
use Hypervel\Oidc\Contracts\LogoutViewResponse;
use Hypervel\Oidc\Http\Controllers\DiscoveryController;
use Hypervel\Oidc\Http\Controllers\LogoutController;
use Hypervel\Oidc\Http\Controllers\UserInfoController;
use Hypervel\Oidc\Http\Responses\SimpleViewResponse;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\TenancyManager;

class Oidc
{
    protected const bool DEFAULT_REGISTERS_ROUTES = true;

    /** @var class-string<ClientSession> */
    protected const string DEFAULT_CLIENT_SESSION_MODEL = ClientSession::class;

    public static bool $registersRoutes = self::DEFAULT_REGISTERS_ROUTES;

    /** @var class-string<ClientSession> */
    protected static string $clientSessionModel = self::DEFAULT_CLIENT_SESSION_MODEL;

    /**
     * Let the application register the protocol routes in its own route groups.
     *
     * This changes route registration for the worker's application.
     */
    #[BootOnly]
    public static function ignoreRoutes(): void
    {
        static::$registersRoutes = false;
    }

    /**
     * Register the OpenID Connect protocol routes.
     *
     * @param null|array<int, mixed> $middleware
     */
    public static function routes(?string $path = null, ?array $middleware = null): void
    {
        $app = Container::getInstance();

        if ($app instanceof CachesRoutes && $app->routesAreCached()) {
            return;
        }

        $router = $app->make(Registrar::class);
        $config = $app->make(Repository::class);
        $path ??= $config->string('oidc.path');
        $middleware ??= $config->array('oidc.middleware');

        $router->get('/.well-known/openid-configuration', DiscoveryController::class)
            ->name('oidc.discovery')->middleware([...$middleware, SetCacheHeaders::using('etag')]);
        $router->get('/{issuerPath}/.well-known/openid-configuration', DiscoveryController::class)
            ->name('oidc.discovery.path')->where('issuerPath', '.*')->middleware([...$middleware, SetCacheHeaders::using('etag')]);

        $guard = $config->nullableString('passport.guard');
        $sessionMiddleware = $app->bound(TenancyManager::class)
            ? [$guard ? 'tenancy.session:' . $guard : 'tenancy.session']
            : [];

        $router->group(['prefix' => $path, 'as' => 'oidc.', 'middleware' => $middleware], static function () use ($router, $sessionMiddleware): void {
            $router->match(['GET', 'POST'], '/userinfo', UserInfoController::class)->name('userinfo');
            $router->get('/logout', [LogoutController::class, 'show'])->name('logout')->middleware(['web', ...$sessionMiddleware, FrameGuard::class])->block();
            $router->post('/logout', [LogoutController::class, 'store'])->name('logout.store');
            $router->post('/logout/confirm', [LogoutController::class, 'confirm'])->name('logout.confirm')->middleware(['web', ...$sessionMiddleware, FrameGuard::class])->block();
        });
    }

    /**
     * Register the application's logout confirmation view.
     *
     * The binding persists on the worker; each response gets its own parameters.
     *
     * @param (Closure(array<string, mixed>): mixed)|string $view
     */
    #[BootOnly]
    public static function logoutView(Closure|string $view): void
    {
        Container::getInstance()->bind(LogoutViewResponse::class, static fn (ContainerContract $app): SimpleViewResponse => new SimpleViewResponse($view, $app->make(ResponseFactory::class)));
    }

    /**
     * Register the model used for relying-party browser sessions.
     *
     * The model class persists in a static property and affects every request on the worker.
     *
     * @param class-string<ClientSession> $model
     */
    #[BootOnly]
    public static function useClientSessionModel(string $model): void
    {
        static::$clientSessionModel = $model;
    }

    /**
     * Get the registered relying-party session model.
     *
     * @return class-string<ClientSession>
     */
    public static function clientSessionModel(): string
    {
        return static::$clientSessionModel;
    }

    /**
     * Create a relying-party session model using the registered class.
     */
    public static function clientSession(): ClientSession
    {
        $model = static::clientSessionModel();

        return new $model;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$registersRoutes = self::DEFAULT_REGISTERS_ROUTES;
        static::$clientSessionModel = self::DEFAULT_CLIENT_SESSION_MODEL;
    }
}
