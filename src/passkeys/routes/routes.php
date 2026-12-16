<?php

declare(strict_types=1);

use Hypervel\Container\Container;
use Hypervel\Passkeys\Http\Controllers\PasskeyConfirmationController;
use Hypervel\Passkeys\Http\Controllers\PasskeyLoginController;
use Hypervel\Passkeys\Http\Controllers\PasskeyRegistrationController;
use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\TenancyManager;

$usesTenancy = Container::getInstance()->bound(TenancyManager::class);
$groupMiddleware = config()->array('passkeys.middleware');
$guard = config()->nullableString('passkeys.guard');

if ($usesTenancy) {
    $groupMiddleware[] = 'tenancy.resolve-domain:optional';
    $groupMiddleware[] = ($guard !== null && $guard !== '') ? 'tenancy.session:' . $guard : 'tenancy.session';
}

if ($guard !== null && $guard !== '') {
    $groupMiddleware[] = 'auth.guard:' . $guard;
}

Route::group(['middleware' => $groupMiddleware], function () use ($usesTenancy) {
    $managementMiddleware = array_values(array_filter(config()->array('passkeys.management_middleware')));
    $authenticatedMiddleware = $usesTenancy ? ['auth', 'tenancy.access:optional'] : ['auth'];

    $middleware = function (string ...$middleware): array {
        $throttle = config()->nullableString('passkeys.throttle', 'throttle:6,1');

        return array_values(array_filter([...$middleware, $throttle]));
    };

    Route::get('/passkeys/login/options', [PasskeyLoginController::class, 'index'])
        ->middleware($middleware('guest'))
        ->name('passkey.login-options');

    Route::post('/passkeys/login', [PasskeyLoginController::class, 'store'])
        ->middleware($middleware('guest'))
        ->name('passkey.login');

    Route::middleware($authenticatedMiddleware)->group(function () use ($managementMiddleware, $middleware) {
        Route::get('/passkeys/confirm/options', [PasskeyConfirmationController::class, 'index'])
            ->middleware($middleware())
            ->name('passkey.confirm-options');

        Route::post('/passkeys/confirm', [PasskeyConfirmationController::class, 'store'])
            ->middleware($middleware())
            ->name('passkey.confirm');

        Route::get('/user/passkeys/options', [PasskeyRegistrationController::class, 'index'])
            ->middleware($middleware(...$managementMiddleware))
            ->name('passkey.registration-options');

        Route::post('/user/passkeys', [PasskeyRegistrationController::class, 'store'])
            ->middleware($middleware(...$managementMiddleware))
            ->name('passkey.store');

        Route::delete('/user/passkeys/{passkey}', [PasskeyRegistrationController::class, 'destroy'])
            ->middleware($managementMiddleware)
            ->name('passkey.destroy');
    });
});
