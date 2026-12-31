<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Http\Controllers;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Hypervel\Fortify\Contracts\TwoFactorConfirmedResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\Controller;
use Hypervel\Validation\ValidationException;

class ConfirmedTwoFactorAuthenticationController extends Controller
{
    /**
     * Confirm two factor authentication for the user.
     */
    public function store(Request $request, ConfirmTwoFactorAuthentication $confirm): TwoFactorConfirmedResponse
    {
        /** @var Authenticatable&Model $user */
        $user = $request->user();

        try {
            $input = $request->validateWithBag('confirmTwoFactorAuthentication', [
                'one_time_password' => ['required', 'string'],
            ]);

            $confirm($user, $input['one_time_password']);
        } catch (ValidationException $exception) {
            if ($request->hasSession()) {
                $request->session()->flash('two_factor_confirmation_failed', true);
            }

            throw $exception;
        }

        return app(TwoFactorConfirmedResponse::class);
    }
}
