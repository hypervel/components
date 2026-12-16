<?php

declare(strict_types=1);

use Hypervel\Http\Middleware\FrameGuard;
use Hypervel\Http\Middleware\SetCacheHeaders;
use Hypervel\Passport\Passport;
use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\TenancyManager;

$guard = config()->nullableString('passport.guard');
$usesTenancy = app()->bound(TenancyManager::class);
$sessionMiddleware = $usesTenancy
    ? [$guard ? 'tenancy.session:' . $guard : 'tenancy.session']
    : [];
$accessMiddleware = $usesTenancy ? ['tenancy.access:optional'] : [];

Route::get('/jwks', [
    'uses' => 'ServerMetadataController@jwks',
    'as' => 'jwks',
    'middleware' => SetCacheHeaders::using('etag'),
]);

Route::post('/token', [
    'uses' => 'AccessTokenController@issueToken',
    'as' => 'token',
    'middleware' => 'throttle:passport',
]);

Route::post('/revoke', [
    'uses' => 'TokenManagementController@revoke',
    'as' => 'token.revoke',
    'middleware' => 'throttle:passport',
]);

Route::post('/introspect', [
    'uses' => 'TokenManagementController@introspect',
    'as' => 'token.introspect',
]);

Route::post('/par', [
    'uses' => 'PushedAuthorizationRequestController@store',
    'as' => 'par',
    'middleware' => 'throttle:passport',
]);

if (Passport::$dynamicClientRegistrationEnabled) {
    Route::post('/register', [
        'uses' => 'ClientRegistrationController@store',
        'as' => 'clients.register',
        'middleware' => 'throttle:passport',
    ]);
}

Route::get('/authorize', [
    'uses' => 'AuthorizationController@authorize',
    'as' => 'authorizations.authorize',
    'middleware' => ['web', ...$sessionMiddleware, FrameGuard::class],
])->block();

Route::post('/authorize', [
    'uses' => 'AuthorizationController@store',
    'as' => 'authorizations.store',
]);

Route::get('/authorize/resume/{authorization}', [
    'uses' => 'AuthorizationController@resume',
    'as' => 'authorizations.resume',
    'middleware' => ['web', ...$sessionMiddleware, FrameGuard::class],
])->block();

if (Passport::$deviceCodeGrantEnabled) {
    Route::get('/device', [
        'uses' => 'DeviceUserCodeController',
        'as' => 'device',
        'middleware' => ['web', ...$sessionMiddleware, FrameGuard::class],
    ]);

    Route::post('/device/code', [
        'uses' => 'DeviceCodeController',
        'as' => 'device.code',
        'middleware' => 'throttle:passport',
    ]);
}

Route::middleware(['web', ...$sessionMiddleware, $guard ? 'auth:' . $guard : 'auth'])->group(function () use ($accessMiddleware): void {
    // Switching accounts logs the user out, so non-members on a shared platform cookie must still reach it.
    Route::post('/authorize/account/switch', [
        'uses' => 'AuthorizationController@switchAccount',
        'as' => 'authorizations.account.switch',
        'middleware' => [FrameGuard::class],
    ])->block();

    Route::middleware($accessMiddleware)->group(function (): void {
        Route::post('/token/refresh', [
            'uses' => 'TransientTokenController@refresh',
            'as' => 'token.refresh',
        ]);

        Route::post('/authorize/consent', [
            'uses' => 'ApproveAuthorizationController@approve',
            'as' => 'authorizations.approve',
            'middleware' => [FrameGuard::class],
        ])->block();

        Route::delete('/authorize/consent', [
            'uses' => 'DenyAuthorizationController@deny',
            'as' => 'authorizations.deny',
            'middleware' => [FrameGuard::class],
        ])->block();

        Route::post('/authorize/account/continue', [
            'uses' => 'AuthorizationController@continueAsCurrentAccount',
            'as' => 'authorizations.account.continue',
            'middleware' => [FrameGuard::class],
        ])->block();

        if (Passport::$deviceCodeGrantEnabled) {
            Route::get('/device/authorize', [
                'uses' => 'DeviceAuthorizationController',
                'as' => 'device.authorizations.authorize',
                'middleware' => [FrameGuard::class, 'throttle:passport'],
            ])->block();

            Route::post('/device/authorize', [
                'uses' => 'ApproveDeviceAuthorizationController',
                'as' => 'device.authorizations.approve',
                'middleware' => [FrameGuard::class],
            ])->block();

            Route::delete('/device/authorize', [
                'uses' => 'DenyDeviceAuthorizationController',
                'as' => 'device.authorizations.deny',
                'middleware' => [FrameGuard::class],
            ])->block();
        }
    });

    // Deprecated JSON management routes are omitted; applications define their own routes.
});
