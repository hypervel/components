<?php

declare(strict_types=1);

namespace Hypervel\Fortify;

use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Config\Repository as Config;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelWriteCanceledException;
use Hypervel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Hypervel\Fortify\Contracts\TwoFactorAuthenticationUser;
use Hypervel\Fortify\Events\RecoveryCodeReplaced;
use LogicException;
use SensitiveParameter;
use UnexpectedValueException;

use function array_key_exists;
use function array_map;
use function hash_equals;
use function is_array;
use function is_null;
use function is_string;
use function json_decode;
use function json_encode;

/**
 * @phpstan-require-extends Model
 * @phpstan-require-implements Authenticatable
 * @phpstan-require-implements TwoFactorAuthenticationUser
 */
trait TwoFactorAuthenticatable
{
    /**
     * Determine if two-factor authentication has been enabled.
     */
    public function hasEnabledTwoFactorAuthentication(): bool
    {
        $requiresConfirmation = Fortify::confirmsTwoFactorAuthentication();

        if (! array_key_exists('two_factor_secret', $this->attributes)) {
            $this->throwMissingAttributeExceptionIfApplicable('two_factor_secret');
        }

        if ($requiresConfirmation && ! array_key_exists('two_factor_confirmed_at', $this->attributes)) {
            $this->throwMissingAttributeExceptionIfApplicable('two_factor_confirmed_at');
        }

        if ($requiresConfirmation) {
            return ! is_null($this->two_factor_secret)
                   && ! is_null($this->two_factor_confirmed_at);
        }

        return ! is_null($this->two_factor_secret);
    }

    /**
     * Determine if the user's two factor authentication has recovery codes.
     */
    public function hasRecoveryCodes(): bool
    {
        return $this->two_factor_recovery_codes !== null
            && $this->two_factor_recovery_codes !== '';
    }

    /**
     * Get the user's two factor authentication recovery codes.
     */
    public function recoveryCodes(): array
    {
        if (! $this->hasRecoveryCodes()) {
            return [];
        }

        $codes = json_decode(
            Fortify::currentEncrypter()->decrypt($this->two_factor_recovery_codes),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        if (! is_array($codes)) {
            throw new UnexpectedValueException('Two-factor recovery codes must decode to an array.');
        }

        return $codes;
    }

    /**
     * Consume the given recovery code if it is still valid.
     */
    public function consumeRecoveryCode(#[SensitiveParameter] string $code): bool
    {
        $connection = $this->getConnectionForWrite();
        if ($connection->hasApplicableTransaction()) {
            throw new LogicException('Consume the recovery code outside a transaction so a rollback cannot make it valid again.');
        }

        $consumed = $connection->transaction(function () use ($code): bool {
            /** @var null|(Model&TwoFactorAuthenticationUser) $user */
            $user = $this->newQuery()
                ->whereKey($this)
                ->lockForUpdate()
                ->first();

            if (! $user instanceof TwoFactorAuthenticationUser) {
                return false;
            }

            $matched = false;
            $replacement = RecoveryCode::generate();

            $codes = array_map(
                static function (mixed $value) use ($code, $replacement, &$matched): mixed {
                    if (! $matched && is_string($value) && hash_equals($value, $code)) {
                        $matched = true;

                        return $replacement;
                    }

                    return $value;
                },
                $user->recoveryCodes(),
            );

            if (! $matched) {
                return false;
            }

            $encryptedCodes = Fortify::currentEncrypter()->encrypt(json_encode($codes, JSON_THROW_ON_ERROR));

            if (! $user->forceFill([
                'two_factor_recovery_codes' => $encryptedCodes,
            ])->save()) {
                throw new ModelWriteCanceledException($user, 'recovery code replacement');
            }

            $this->forceFill([
                'two_factor_recovery_codes' => $encryptedCodes,
            ])->syncOriginalAttribute('two_factor_recovery_codes');

            return true;
        });

        if ($consumed) {
            $this->dispatchRecoveryCodeReplacedEvent($code);
        }

        return $consumed;
    }

    /**
     * Replace the given recovery code with a new one in the user's stored codes.
     */
    public function replaceRecoveryCode(#[SensitiveParameter] string $code): void
    {
        $this->consumeRecoveryCode($code);
    }

    /**
     * Dispatch the recovery code replaced event if listeners are registered.
     */
    protected function dispatchRecoveryCodeReplacedEvent(#[SensitiveParameter] string $code): void
    {
        $events = Container::getInstance()->make(Dispatcher::class);

        if ($events->hasListeners(RecoveryCodeReplaced::class)) {
            $events->dispatch(new RecoveryCodeReplaced($this, $code));
        }
    }

    /**
     * Get the QR code SVG of the user's two factor authentication QR code URL.
     */
    public function twoFactorQrCodeSvg(): string
    {
        return Container::getInstance()
            ->make(TwoFactorQrCodeRenderer::class)
            ->svg($this->twoFactorQrCodeUrl());
    }

    /**
     * Get the two factor authentication QR code URL.
     */
    public function twoFactorQrCodeUrl(): string
    {
        return Container::getInstance()->make(TwoFactorAuthenticationProvider::class)->qrCodeUrl(
            Container::getInstance()->make(Config::class)->string('app.name'),
            $this->{Fortify::username()},
            Fortify::currentEncrypter()->decrypt($this->two_factor_secret)
        );
    }
}
