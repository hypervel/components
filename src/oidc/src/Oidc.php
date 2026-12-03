<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Routing\ResponseFactory;
use Hypervel\Oidc\Contracts\LogoutViewResponse;
use Hypervel\Oidc\Http\Responses\SimpleViewResponse;
use Hypervel\Support\Attributes\BootOnly;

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
