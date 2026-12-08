<?php

declare(strict_types=1);

namespace Hypervel\Socialite\Two;

use Hypervel\Http\RedirectResponse;
use Hypervel\Socialite\Contracts\Provider;

interface ProviderInterface extends Provider
{
    /**
     * Redirect the user to the authentication page for the provider.
     */
    public function redirect(): RedirectResponse;

    /**
     * Get the User instance for the authenticated user.
     */
    public function user(): User;
}
