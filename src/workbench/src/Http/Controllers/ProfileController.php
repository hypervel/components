<?php

declare(strict_types=1);

namespace Hypervel\Workbench\Http\Controllers;

use Hypervel\Contracts\View\View;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Redirect;
use Hypervel\Workbench\Http\Requests\ProfileUpdateRequest;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        // @phpstan-ignore argument.type (AuthServiceProvider adds the Workbench views only when Workbench authentication is enabled.)
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        // @phpstan-ignore method.nonObject (Workbench's account routes require authentication)
        $request->user()->fill($request->validated());

        // @phpstan-ignore method.nonObject (Workbench's account routes require authentication)
        if ($request->user()->isDirty('email')) {
            // @phpstan-ignore property.nonObject (Workbench's account routes require authentication)
            $request->user()->email_verified_at = null;
        }

        // @phpstan-ignore method.nonObject (Workbench's account routes require authentication)
        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        // @phpstan-ignore method.nonObject (Workbench's account routes require authentication)
        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
