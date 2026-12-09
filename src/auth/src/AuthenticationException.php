<?php

declare(strict_types=1);

namespace Hypervel\Auth;

use Exception;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;

use function call_user_func;

class AuthenticationException extends Exception
{
    /**
     * All of the guards that were checked.
     *
     * @var array<int, ?string>
     */
    protected array $guards;

    /**
     * The path the user should be redirected to.
     */
    protected ?string $redirectTo;

    /**
     * The callback that should be used to generate the authentication redirect path.
     *
     * @var null|callable
     */
    protected static $redirectToCallback;

    /**
     * Create a new authentication exception.
     *
     * @param array<int, ?string> $guards
     */
    public function __construct(string $message = 'Unauthenticated.', array $guards = [], ?string $redirectTo = null)
    {
        parent::__construct($message);

        $this->guards = $guards;
        $this->redirectTo = $redirectTo;
    }

    /**
     * Get the guards that were checked.
     *
     * @return array<int, ?string>
     */
    public function guards(): array
    {
        return $this->guards;
    }

    /**
     * Get the path the user should be redirected to.
     */
    public function redirectTo(Request $request): ?string
    {
        if ($this->redirectTo) {
            return $this->redirectTo;
        }

        if (static::$redirectToCallback) {
            return call_user_func(static::$redirectToCallback, $request);
        }

        // The handler resolves the shared login destination only after checking for a JSON response.
        return AuthenticationRedirects::guestDestination($request);
    }

    /**
     * Specify the callback that should be used to generate the redirect path.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every unauthenticated exception.
     */
    #[BootOnly]
    public static function redirectUsing(callable $redirectToCallback): void
    {
        static::$redirectToCallback = $redirectToCallback;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$redirectToCallback = null;
    }
}
