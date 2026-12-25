<?php

declare(strict_types=1);

namespace Hypervel\Workbench\Http\Controllers;

use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Session;
use Hypervel\Support\Str;
use Hypervel\Workbench\Workbench;

use function is_null;

class WorkbenchController extends Controller
{
    /**
     * Start page.
     */
    public function start(Request $request): RedirectResponse
    {
        $workbench = Workbench::config();

        if (is_null($workbench['user'])) {
            return $this->logout($workbench['guard']);
        }

        return $this->login((string) $workbench['user'], $workbench['guard']);
    }

    /**
     * Retrieve the authenticated user identifier and class name.
     *
     * @return array<string, mixed>
     *
     * @phpstan-return array{id?: string|int, className?: string}
     */
    public function user(?string $guard = null): array
    {
        $user = Auth::guard($guard)->user();

        if (! $user) {
            return [];
        }

        return [
            'id' => $user->getAuthIdentifier(),
            'className' => $user::class,
        ];
    }

    /**
     * Login using the given user ID / email.
     */
    public function login(string $userId, ?string $guard = null): RedirectResponse
    {
        $guard = $guard ?: config()->string('auth.defaults.guard');

        /** @var UserProvider $provider */
        $provider = Auth::guard($guard)->getProvider();

        $user = Str::contains($userId, '@')
            ? $provider->retrieveByCredentials(['email' => $userId])
            : $provider->retrieveById($userId);

        abort_if($user === null, 404);

        // Start the new user with a fresh session, so nothing from the previous
        // user, such as a password confirmation, carries over.
        Session::flush();

        // @phpstan-ignore method.notFound (the workbench signs users in and out through a session guard)
        Auth::guard($guard)->login($user);

        return redirect(Workbench::config()['start']);
    }

    /**
     * Log the user out of the application.
     */
    public function logout(?string $guard = null): RedirectResponse
    {
        $guard = $guard ?: config()->string('auth.defaults.guard');

        // @phpstan-ignore method.notFound (the workbench signs users in and out through a session guard)
        Auth::guard($guard)->logout();

        Session::invalidate();

        Session::regenerateToken();

        return redirect(Workbench::config()['start']);
    }
}
