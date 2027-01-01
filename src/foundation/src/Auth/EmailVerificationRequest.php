<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Auth;

use Hypervel\Auth\AuthenticationException;
use Hypervel\Auth\Events\Verified;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Foundation\Http\FormRequest;
use Hypervel\Validation\Validator;

use function hash_equals;
use function sha1;

class EmailVerificationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        if (! hash_equals((string) $user->getKey(), (string) $this->route('id'))) {
            return false;
        }

        if (! hash_equals(sha1($user->getEmailForVerification()), (string) $this->route('hash'))) {
            return false;
        }

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * Fulfill the email verification request.
     */
    public function fulfill(): void
    {
        $user = $this->user() ?? throw new AuthenticationException;
        if ($user->hasVerifiedEmail() || ! $user->markEmailAsVerified()) {
            return;
        }

        $events = $this->container->make(Dispatcher::class);
        if ($events->hasListeners(Verified::class)) {
            $events->dispatch(new Verified($user));
        }
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(Validator $validator): Validator
    {
        return $validator;
    }
}
