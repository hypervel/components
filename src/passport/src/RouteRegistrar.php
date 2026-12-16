<?php

declare(strict_types=1);

namespace Hypervel\Passport;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Http\Middleware\FrameGuard;
use Hypervel\Http\Middleware\SetCacheHeaders;
use Hypervel\Passport\Http\Controllers\AccessTokenController;
use Hypervel\Passport\Http\Controllers\ApproveAuthorizationController;
use Hypervel\Passport\Http\Controllers\ApproveDeviceAuthorizationController;
use Hypervel\Passport\Http\Controllers\AuthorizationController;
use Hypervel\Passport\Http\Controllers\ClientRegistrationController;
use Hypervel\Passport\Http\Controllers\DenyAuthorizationController;
use Hypervel\Passport\Http\Controllers\DenyDeviceAuthorizationController;
use Hypervel\Passport\Http\Controllers\DeviceAuthorizationController;
use Hypervel\Passport\Http\Controllers\DeviceCodeController;
use Hypervel\Passport\Http\Controllers\DeviceUserCodeController;
use Hypervel\Passport\Http\Controllers\PushedAuthorizationRequestController;
use Hypervel\Passport\Http\Controllers\ServerMetadataController;
use Hypervel\Passport\Http\Controllers\TokenManagementController;
use Hypervel\Passport\Http\Controllers\TransientTokenController;
use Hypervel\Tenancy\TenancyManager;

use function preg_match;
use function preg_quote;
use function trim;

class RouteRegistrar
{
    /**
     * Create a new Passport route registrar instance.
     */
    public function __construct(
        protected Registrar $router,
        protected Repository $config,
        protected Application $app,
    ) {
    }

    /**
     * Register all stock Passport routes.
     *
     * @param null|array<int, mixed> $middleware
     */
    public function register(?string $path = null, ?array $middleware = null): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $path ??= $this->config->string('passport.path');
        $middleware ??= $this->config->array('passport.middleware');

        $this->forMetadata($middleware, $path);

        $this->router->group([
            'as' => 'passport.',
            'prefix' => $path,
            'middleware' => $middleware,
        ], function (): void {
            $this->forProtocol();
            $this->forAuthorizationEntry();
            $this->forAuthorization();
        });
    }

    /**
     * Register the authorization server metadata discovery route.
     *
     * @param array<int, mixed> $middleware
     */
    public function forMetadata(array $middleware = [], ?string $path = null): void
    {
        $this->router->get($this->metadataDiscoveryUri($path), [ServerMetadataController::class, 'show'])
            ->where('issuerPath', '.*')
            ->name('passport.metadata')
            ->middleware([...$middleware, SetCacheHeaders::using('etag')]);
    }

    /**
     * Register the stateless OAuth protocol routes.
     *
     * @param array<int, mixed> $introspectMiddleware
     * @param array<int, mixed> $registrationMiddleware
     */
    public function forProtocol(
        string $throttle = 'throttle:passport',
        array $introspectMiddleware = [],
        array $registrationMiddleware = [],
        bool $allowRegistration = true,
    ): void {
        $this->router->get('/jwks', [ServerMetadataController::class, 'jwks'])
            ->name('jwks')
            ->middleware(SetCacheHeaders::using('etag'));

        $this->router->post('/token', [AccessTokenController::class, 'issueToken'])
            ->name('token')
            ->middleware($throttle);

        $this->router->post('/revoke', [TokenManagementController::class, 'revoke'])
            ->name('token.revoke')
            ->middleware($throttle);

        $introspect = $this->router->post('/introspect', [TokenManagementController::class, 'introspect'])
            ->name('token.introspect');

        if ($introspectMiddleware !== []) {
            $introspect->middleware($introspectMiddleware);
        }

        $this->router->post('/par', [PushedAuthorizationRequestController::class, 'store'])
            ->name('par')
            ->middleware($throttle);

        if ($allowRegistration && Passport::$dynamicClientRegistrationEnabled) {
            $this->router->post('/register', [ClientRegistrationController::class, 'store'])
                ->name('clients.register')
                ->middleware([...$registrationMiddleware, $throttle]);
        }

        if (Passport::$deviceCodeGrantEnabled) {
            $this->router->post('/device/code', DeviceCodeController::class)
                ->name('device.code')
                ->middleware($throttle);
        }
    }

    /**
     * Register the browser authorization entry route.
     */
    public function forAuthorizeEndpoint(string $name = 'authorizations.authorize'): void
    {
        $this->router->get('/authorize', [AuthorizationController::class, 'authorize'])
            ->name($name)
            ->middleware(['web', ...$this->sessionMiddleware(), FrameGuard::class])
            ->block();
    }

    /**
     * Register the stock browser entry routes for authorization and device verification.
     */
    public function forAuthorizationEntry(): void
    {
        $this->forAuthorizeEndpoint();

        $this->router->post('/authorize', [AuthorizationController::class, 'store'])
            ->name('authorizations.store');

        if (Passport::$deviceCodeGrantEnabled) {
            $this->router->get('/device', DeviceUserCodeController::class)
                ->name('device')
                ->middleware(['web', ...$this->sessionMiddleware(), FrameGuard::class]);
        }
    }

    /**
     * Register the browser resume, consent, account-selection, refresh and device approval routes.
     */
    public function forAuthorization(): void
    {
        $sessionMiddleware = $this->sessionMiddleware();
        $guard = $this->config->nullableString('passport.guard');
        $accessMiddleware = $this->app->bound(TenancyManager::class) ? ['tenancy.access:optional'] : [];

        $this->router->get('/authorize/resume/{authorization}', [AuthorizationController::class, 'resume'])
            ->name('authorizations.resume')
            ->middleware(['web', ...$sessionMiddleware, FrameGuard::class])
            ->block();

        $this->router->group([
            'middleware' => ['web', ...$sessionMiddleware, $guard ? 'auth:' . $guard : 'auth'],
        ], function () use ($accessMiddleware): void {
            // Switching accounts logs the user out, so non-members on a shared platform cookie must still reach it.
            $this->router->post('/authorize/account/switch', [AuthorizationController::class, 'switchAccount'])
                ->name('authorizations.account.switch')
                ->middleware(FrameGuard::class)
                ->block();

            $this->router->group(['middleware' => $accessMiddleware], function (): void {
                $this->router->post('/token/refresh', [TransientTokenController::class, 'refresh'])
                    ->name('token.refresh');

                $this->router->post('/authorize/consent', [ApproveAuthorizationController::class, 'approve'])
                    ->name('authorizations.approve')
                    ->middleware(FrameGuard::class)
                    ->block();

                $this->router->delete('/authorize/consent', [DenyAuthorizationController::class, 'deny'])
                    ->name('authorizations.deny')
                    ->middleware(FrameGuard::class)
                    ->block();

                $this->router->post('/authorize/account/continue', [AuthorizationController::class, 'continueAsCurrentAccount'])
                    ->name('authorizations.account.continue')
                    ->middleware(FrameGuard::class)
                    ->block();

                if (Passport::$deviceCodeGrantEnabled) {
                    $this->router->get('/device/authorize', DeviceAuthorizationController::class)
                        ->name('device.authorizations.authorize')
                        ->middleware([FrameGuard::class, 'throttle:passport'])
                        ->block();

                    $this->router->post('/device/authorize', ApproveDeviceAuthorizationController::class)
                        ->name('device.authorizations.approve')
                        ->middleware(FrameGuard::class)
                        ->block();

                    $this->router->delete('/device/authorize', DenyDeviceAuthorizationController::class)
                        ->name('device.authorizations.deny')
                        ->middleware(FrameGuard::class)
                        ->block();
                }
            });

            // Deprecated JSON management routes are omitted; applications define their own routes.
        });
    }

    /**
     * Resolve the RFC 8414 discovery URI, preserving a path-resolved tenant placeholder when present.
     */
    protected function metadataDiscoveryUri(?string $path): string
    {
        if ($path !== null && $this->app->bound(TenancyManager::class)) {
            $parameter = preg_quote($this->config->string('tenancy.resolvers.path.parameter'), '#');

            if (preg_match('#^(?:[^/]+/)*\{' . $parameter . '(?::[^}]+)?\}(?=/|$)#', trim($path, '/'), $matches) === 1) {
                return '/.well-known/oauth-authorization-server/' . $matches[0] . '/{issuerPath?}';
            }
        }

        return '/.well-known/oauth-authorization-server/{issuerPath?}';
    }

    /**
     * Resolve the tenant session verification middleware for Passport's browser routes.
     *
     * @return list<string>
     */
    protected function sessionMiddleware(): array
    {
        if (! $this->app->bound(TenancyManager::class)) {
            return [];
        }

        $guard = $this->config->nullableString('passport.guard');

        return [$guard ? 'tenancy.session:' . $guard : 'tenancy.session'];
    }
}
