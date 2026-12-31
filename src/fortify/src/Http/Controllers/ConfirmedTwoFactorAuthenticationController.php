<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Http\Controllers;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Hypervel\Fortify\Contracts\TwoFactorConfirmedResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\Controller;
use Hypervel\Validation\ValidationException;

use function is_int;
use function is_string;

class ConfirmedTwoFactorAuthenticationController extends Controller
{
    /**
     * Confirm two factor authentication for the user.
     */
    public function store(Request $request, ConfirmTwoFactorAuthentication $confirm): TwoFactorConfirmedResponse|RedirectResponse
    {
        /** @var Authenticatable&Model $user */
        $user = $request->user();

        $code = $request->input('code');
        try {
            $confirm($user, is_string($code) || is_int($code) ? (string) $code : '');
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            $errorBag = $request->input('_error_bag');

            return back()->with('two_factor_confirmation_failed', true)
                ->withErrors($exception->errors(), is_string($errorBag) ? $errorBag : $exception->errorBag);
        }

        return app(TwoFactorConfirmedResponse::class);
    }
}
