<?php

declare(strict_types=1);

namespace Hypervel\Auth\Passwords;

use Closure;
use Hypervel\Auth\Events\PasswordResetLinkSent;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Hypervel\Contracts\Auth\PasswordBroker as PasswordBrokerContract;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Timebox;
use SensitiveParameter;
use UnexpectedValueException;

use function is_null;

class PasswordBroker implements PasswordBrokerContract
{
    /**
     * The coroutine context key holding the broker name currently sending a reset link.
     */
    public const string SENDING_BROKER_CONTEXT_KEY = '__auth.passwords.sending_broker';

    /**
     * The timebox instance.
     */
    protected Timebox $timebox;

    /**
     * Create a new password broker instance.
     *
     * @param int $timeboxDuration the number of microseconds that the timebox should wait for
     */
    public function __construct(
        #[SensitiveParameter]
        protected TokenRepositoryInterface $tokens,
        protected UserProvider $users,
        protected string $name,
        protected ?Dispatcher $events = null,
        ?Timebox $timebox = null,
        protected int $timeboxDuration = 200000,
    ) {
        $this->timebox = $timebox ?: new Timebox;
    }

    /**
     * Send a password reset link to a user.
     */
    public function sendResetLink(#[SensitiveParameter] array $credentials, ?Closure $callback = null): string
    {
        return (clone $this->timebox)->call(function () use ($credentials, $callback) {
            // First we will check to see if we found a user at the given credentials and
            // if we did not we will redirect back to this current URI with a piece of
            // "flash" data in the session to indicate to the developers the errors.
            $user = $this->getUser($credentials);

            if (is_null($user)) {
                return static::INVALID_USER;
            }

            if ($this->tokens->recentlyCreatedToken($user)) {
                return static::RESET_THROTTLED;
            }

            $token = $this->tokens->create($user);

            $hadPrevious = CoroutineContext::has(self::SENDING_BROKER_CONTEXT_KEY);
            $previous = CoroutineContext::get(self::SENDING_BROKER_CONTEXT_KEY);
            CoroutineContext::set(self::SENDING_BROKER_CONTEXT_KEY, $this->name);

            try {
                if ($callback) {
                    return $callback($user, $token) ?? static::RESET_LINK_SENT;
                }

                // Once we have the reset token, we are ready to send the message out to this
                // user with a link to reset their password. We will then redirect back to
                // the current URI having nothing set in the session to indicate errors.
                $user->sendPasswordResetNotification($token);
            } finally {
                $hadPrevious
                    ? CoroutineContext::set(self::SENDING_BROKER_CONTEXT_KEY, $previous)
                    : CoroutineContext::forget(self::SENDING_BROKER_CONTEXT_KEY);
            }

            if ($this->events?->hasListeners(PasswordResetLinkSent::class)) {
                $this->events->dispatch(new PasswordResetLinkSent($user));
            }

            return static::RESET_LINK_SENT;
        }, $this->timeboxDuration);
    }

    /**
     * Reset the password for the given token.
     */
    public function reset(#[SensitiveParameter] array $credentials, Closure $callback): mixed
    {
        return (clone $this->timebox)->call(function ($timebox) use ($credentials, $callback) {
            $user = $this->validateReset($credentials);

            // If the responses from the validate method is not a user instance, we will
            // assume that it is a redirect and simply return it from this method and
            // the user is properly redirected having an error message on the post.
            if (! $user instanceof CanResetPasswordContract) {
                return $user;
            }

            $password = $credentials['password'];

            // Once the reset has been validated, we'll call the given callback with the
            // new password. This gives the user an opportunity to store the password
            // in their persistent storage. Then we'll delete the token and return.
            $callback($user, $password);

            $this->tokens->delete($user);

            $timebox->returnEarly();

            return static::PASSWORD_RESET;
        }, $this->timeboxDuration);
    }

    /**
     * Validate a password reset for the given credentials.
     *
     * @param array<array-key, mixed> $credentials
     */
    protected function validateReset(#[SensitiveParameter] array $credentials): CanResetPasswordContract|string
    {
        if (is_null($user = $this->getUser($credentials))) {
            return static::INVALID_USER;
        }

        if (! $this->tokens->exists($user, $credentials['token'])) {
            return static::INVALID_TOKEN;
        }

        return $user;
    }

    /**
     * Get the user for the given credentials.
     *
     * @throws UnexpectedValueException
     */
    public function getUser(#[SensitiveParameter] array $credentials): ?CanResetPasswordContract
    {
        $credentials = Arr::except($credentials, ['token']);

        $user = $this->users->retrieveByCredentials($credentials);

        if ($user && ! $user instanceof CanResetPasswordContract) {
            throw new UnexpectedValueException('User must implement CanResetPassword interface.');
        }

        return $user;
    }

    /**
     * Create a new password reset token for the given user.
     */
    public function createToken(CanResetPasswordContract $user): string
    {
        return $this->tokens->create($user);
    }

    /**
     * Delete password reset tokens of the given user.
     */
    public function deleteToken(CanResetPasswordContract $user): void
    {
        $this->tokens->delete($user);
    }

    /**
     * Validate the given password reset token.
     */
    public function tokenExists(CanResetPasswordContract $user, #[SensitiveParameter] string $token): bool
    {
        return $this->tokens->exists($user, $token);
    }

    /**
     * Get the password reset token repository implementation.
     */
    public function getRepository(): TokenRepositoryInterface
    {
        return $this->tokens;
    }

    /**
     * Get the timebox instance used by the broker.
     */
    public function getTimebox(): Timebox
    {
        return $this->timebox;
    }

    /**
     * Set the event dispatcher instance.
     *
     * The dispatcher is stored on the worker-lifetime broker and affects every
     * subsequent password reset-link event.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setDispatcher(Dispatcher $events): void
    {
        $this->events = $events;
    }
}
