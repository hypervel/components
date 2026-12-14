<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Auth;

use Closure;
use SensitiveParameter;
use UnexpectedValueException;

interface PasswordBroker
{
    /**
     * Constant representing a successfully sent reminder.
     */
    public const string RESET_LINK_SENT = 'passwords.sent';

    /**
     * Constant representing a successfully reset password.
     */
    public const string PASSWORD_RESET = 'passwords.reset';

    /**
     * Constant representing the user not found response.
     */
    public const string INVALID_USER = 'passwords.user';

    /**
     * Constant representing an invalid token.
     */
    public const string INVALID_TOKEN = 'passwords.token';

    /**
     * Constant representing a throttled reset attempt.
     */
    public const string RESET_THROTTLED = 'passwords.throttled';

    /**
     * Send a password reset link to a user.
     *
     * @param array<array-key, mixed> $credentials
     */
    public function sendResetLink(#[SensitiveParameter] array $credentials, ?Closure $callback = null): string;

    /**
     * Reset the password for the given token.
     *
     * @param array<array-key, mixed> $credentials
     */
    public function reset(#[SensitiveParameter] array $credentials, Closure $callback): mixed;

    /**
     * Get the user for the given credentials.
     *
     * @param array<array-key, mixed> $credentials
     *
     * @throws UnexpectedValueException
     */
    public function getUser(#[SensitiveParameter] array $credentials): ?CanResetPassword;

    /**
     * Create a new password reset token for the given user.
     */
    public function createToken(CanResetPassword $user): string;

    /**
     * Delete password reset tokens of the given user.
     */
    public function deleteToken(CanResetPassword $user): void;

    /**
     * Validate the given password reset token.
     */
    public function tokenExists(CanResetPassword $user, #[SensitiveParameter] string $token): bool;
}
