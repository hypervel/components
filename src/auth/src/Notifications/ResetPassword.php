<?php

declare(strict_types=1);

namespace Hypervel\Auth\Notifications;

use Closure;
use Hypervel\Auth\AuthConfig;
use Hypervel\Auth\Passwords\PasswordBroker;
use Hypervel\Auth\Passwords\PasswordBrokerManager;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Config\Repository as ConfigContract;
use Hypervel\Contracts\Mail\Mailable;
use Hypervel\Notifications\Messages\MailMessage;
use Hypervel\Notifications\Notification;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Lang;
use Hypervel\Support\Facades\Password;
use InvalidArgumentException;
use SensitiveParameter;

use function call_user_func;

class ResetPassword extends Notification
{
    /**
     * The callback that should be used to create the reset password URL.
     *
     * @var null|(Closure(mixed, string): string)
     */
    public static ?Closure $createUrlCallback = null;

    /**
     * The callback that should be used to build the mail message.
     *
     * @var null|(Closure(mixed, string): (Mailable|MailMessage))
     */
    public static ?Closure $toMailCallback = null;

    /**
     * The number of minutes until the reset token expires.
     */
    public int $expireMinutes;

    /**
     * Create a notification instance.
     */
    public function __construct(
        #[SensitiveParameter]
        public string $token,
    ) {
        $this->expireMinutes = $this->resolveExpireMinutes();
    }

    /**
     * Get the notification's channels.
     *
     * @return array<int, string>
     */
    public function via(mixed $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Build the mail representation of the notification.
     */
    public function toMail(mixed $notifiable): MailMessage|Mailable
    {
        if (static::$toMailCallback) {
            return call_user_func(static::$toMailCallback, $notifiable, $this->token);
        }

        return $this->buildMailMessage($this->resetUrl($notifiable));
    }

    /**
     * Get the reset password notification mail message for the given URL.
     */
    protected function buildMailMessage(string $url): MailMessage
    {
        return (new MailMessage)
            ->subject(Lang::string('Reset your password'))
            ->line(Lang::get('You are receiving this email because we received a password reset request for your account.'))
            ->action(Lang::string('Reset Password'), $url)
            ->line(Lang::get('This password reset link will expire in :count minutes.', ['count' => $this->expireMinutes]))
            ->line(Lang::get('If you did not request a password reset, no further action is required.'));
    }

    /**
     * Resolve the expiry minutes from the broker sending this notification.
     *
     * Reads the sending broker stamped by PasswordBroker::sendResetLink();
     * outside a send flow (tests, previews), resolves the current default broker.
     *
     * @throws InvalidArgumentException
     */
    protected function resolveExpireMinutes(): int
    {
        $broker = CoroutineContext::get(PasswordBroker::SENDING_BROKER_CONTEXT_KEY)
            ?? Password::getDefaultDriver();

        $settings = AuthConfig::broker(Container::getInstance()->make(ConfigContract::class), $broker);

        return Arr::integer($settings ?? [], 'expire', PasswordBrokerManager::DEFAULT_EXPIRE_MINUTES);
    }

    /**
     * Get the reset URL for the given notifiable.
     */
    protected function resetUrl(mixed $notifiable): string
    {
        if (static::$createUrlCallback) {
            return call_user_func(static::$createUrlCallback, $notifiable, $this->token);
        }

        return url(route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false));
    }

    /**
     * Set a callback that should be used when creating the reset password button URL.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every reset-password notification.
     *
     * @param Closure(mixed, string): string $callback
     */
    #[BootOnly]
    public static function createUrlUsing(Closure $callback): void
    {
        static::$createUrlCallback = $callback;
    }

    /**
     * Set a callback that should be used when building the notification mail message.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every reset-password notification.
     *
     * @param Closure(mixed, string): (Mailable|MailMessage) $callback
     */
    #[BootOnly]
    public static function toMailUsing(Closure $callback): void
    {
        static::$toMailCallback = $callback;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$createUrlCallback = null;
        static::$toMailCallback = null;
    }
}
