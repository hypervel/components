<?php

declare(strict_types=1);

namespace Hypervel\Fortify;

use Hypervel\Container\Container;
use Hypervel\Fortify\Actions\DisableTwoFactorAuthentication;
use Hypervel\Foundation\Http\FormRequest;

use function is_null;
use function time;

/**
 * @mixin FormRequest
 */
trait InteractsWithTwoFactorState
{
    /**
     * Ensure the two-factor authentication state is valid and handle transitions.
     */
    public function ensureStateIsValid(): void
    {
        if (! Fortify::confirmsTwoFactorAuthentication()) {
            return;
        }

        $currentTime = time();

        // @phpstan-ignore method.nonObject (the two-factor settings request comes from an authenticated user)
        if (! $this->user()->hasEnabledTwoFactorAuthentication()) {
            $this->session()->put('two_factor_empty_at', $currentTime);
        }

        if ($this->hasJustBegunConfirmingTwoFactorAuthentication()) {
            $this->session()->put('two_factor_confirming_at', $currentTime);
        }

        if ($this->neverFinishedConfirmingTwoFactorAuthentication($currentTime)) {
            // @phpstan-ignore argument.type (the two-factor settings request comes from an authenticated user)
            Container::getInstance()->make(DisableTwoFactorAuthentication::class)($this->user());

            $this->session()->put('two_factor_empty_at', $currentTime);
            $this->session()->remove('two_factor_confirming_at');
        }
    }

    /**
     * Determine if two-factor authentication is just now being confirmed within the last request cycle.
     */
    protected function hasJustBegunConfirmingTwoFactorAuthentication(): bool
    {
        // @phpstan-ignore property.nonObject (the two-factor settings request comes from an authenticated user)
        return ! is_null($this->user()->two_factor_secret)
            // @phpstan-ignore property.nonObject (the two-factor settings request comes from an authenticated user)
            && is_null($this->user()->two_factor_confirmed_at)
            && $this->session()->has('two_factor_empty_at')
            && is_null($this->session()->get('two_factor_confirming_at'));
    }

    /**
     * Determine if two-factor authentication was never totally confirmed once confirmation started.
     */
    protected function neverFinishedConfirmingTwoFactorAuthentication(int $currentTime): bool
    {
        return ! $this->session()->has('two_factor_confirmation_failed')
            // @phpstan-ignore property.nonObject (the two-factor settings request comes from an authenticated user)
            && is_null($this->user()->two_factor_confirmed_at)
            && (int) $this->session()->get('two_factor_confirming_at', 0) !== $currentTime;
    }
}
