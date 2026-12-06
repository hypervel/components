<?php

declare(strict_types=1);

use Hypervel\Http\Request;
use Hypervel\Oidc\AuthenticationContext;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Hash;
use Hypervel\Support\Facades\Route;

Route::middleware('web')->group(function (): void {
    Route::get('/login', static fn () => view('conformance::login'))->name('login');
    Route::post('/login', static function (Request $request) {
        $credentials = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        abort_unless(Auth::guard('web')->attempt($credentials), 422, 'Invalid credentials.');
        $request->session()->regenerate();
        app(AuthenticationContext::class)->recordAuthentication('web', acr: '1', amr: ['pwd']);

        return redirect()->intended('/');
    })->block();

    Route::middleware('auth:web')->group(function (): void {
        Route::get('/confirm-password', static fn () => view('conformance::confirm'))->name('password.confirm');
        Route::post('/confirm-password', static function (Request $request) {
            $validated = $request->validate(['password' => 'required|string']);
            abort_unless(Hash::check($validated['password'], Auth::guard('web')->user()->getAuthPassword()), 422, 'Invalid password.');
            $request->session()->passwordConfirmed('web');
            app(AuthenticationContext::class)->recordAuthentication('web', acr: '1', amr: ['pwd']);

            return redirect()->intended('/');
        })->block();
    });

    Route::get('/', static fn () => 'OpenID conformance workbench');
});
