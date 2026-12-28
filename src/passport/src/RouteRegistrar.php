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

        $this->forMetadata($middleware);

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
    public function forMetadata(array $middleware = []): void
    {
        $this->router->get('/.well-known/oauth-authorization-server/{issuerPath?}', [ServerMetadataController::class, 'show'])
            ->where('issuerPath', '.*')
            ->name('passport.metadata')
            ->middleware([...$middleware, SetCacheHeaders::using('etag')]);
    }

    /**
     * Register the stateless OAuth protocol routes.
     */
    public function forProtocol(): void
    {
        $throttle = 'throttle:passport';

        $this->router->get('/jwks', [ServerMetadataController::class, 'jwks'])
            ->name('jwks')
            ->middleware(SetCacheHeaders::using('etag'));

        $this->router->post('/token', [AccessTokenController::class, 'issueToken'])
            ->name('token')
            ->middleware($throttle);

        $this->router->post('/revoke', [TokenManagementController::class, 'revoke'])
            ->name('token.revoke')
            ->middleware($throttle);

        $this->router->post('/introspect', [TokenManagementController::class, 'introspect'])
            ->name('token.introspect');

        $this->router->post('/par', [PushedAuthorizationRequestController::class, 'store'])
            ->name('par')
            ->middleware($throttle);

        if (Passport::$dynamicClientRegistrationEnabled) {
            $this->router->post('/register', [ClientRegistrationController::class, 'store'])
                ->name('clients.register')
                ->middleware($throttle);
        }

        if (Passport::$deviceCodeGrantEnabled) {
            $this->router->post('/device/code', DeviceCodeController::class)
                ->name('device.code')
                ->middleware($throttle);
        }
    }

    /**
     * Register the stock browser entry routes for authorization and device verification.
     */
    public function forAuthorizationEntry(): void
    {
        $this->router->get('/authorize', [AuthorizationController::class, 'authorize'])
            ->name('authorizations.authorize')
            ->middleware(['web', FrameGuard::class])
            ->block();

        $this->router->post('/authorize', [AuthorizationController::class, 'store'])
            ->name('authorizations.store');

        if (Passport::$deviceCodeGrantEnabled) {
            $this->router->get('/device', DeviceUserCodeController::class)
                ->name('device')
                ->middleware(['web', FrameGuard::class]);
        }
    }

    /**
     * Register the browser resume, consent, account-selection, refresh and device approval routes.
     */
    public function forAuthorization(): void
    {
        $guard = $this->config->nullableString('passport.guard');

        $this->router->get('/authorize/resume/{authorization}', [AuthorizationController::class, 'resume'])
            ->name('authorizations.resume')
            ->middleware(['web', FrameGuard::class])
            ->block();

        $this->router->group([
            'middleware' => ['web', $guard ? 'auth:' . $guard : 'auth'],
        ], function (): void {
            $this->router->post('/authorize/account/switch', [AuthorizationController::class, 'switchAccount'])
                ->name('authorizations.account.switch')
                ->middleware(FrameGuard::class)
                ->block();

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

            // Deprecated JSON management routes are omitted; applications define their own routes.
        });
    }
}
