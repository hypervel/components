<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Support;

use Hypervel\Contracts\Auth\Factory;
use Hypervel\Coroutine\Coroutine;
use Hypervel\OpenTelemetry\OpenTelemetryManager;
use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use Throwable;
use Traversable;
use UnexpectedValueException;

use function is_array;
use function is_int;
use function is_string;
use function iterator_to_array;

class UserContextResolver
{
    use LogsMessagesTrait;

    // Development-status conventions are defined here rather than imported, because
    // the sem-conv package removes renamed incubating constants in minor releases.
    protected const string USER_ID_ATTRIBUTE = 'user.id';

    /**
     * Create an authenticated-user context resolver.
     */
    public function __construct(
        protected Factory $auth,
        protected OpenTelemetryManager $manager,
    ) {
    }

    /**
     * Resolve user attributes at most once for a request.
     *
     * @return array<string, mixed>
     */
    public function resolve(RequestTelemetryState $state): array
    {
        if ($state->userResolved) {
            return $state->userAttributes;
        }

        $state->userResolved = true;
        $guard = $this->auth->guard();

        if (! $guard->hasUser() || ($user = $guard->user()) === null) {
            return [];
        }

        $resolver = $this->manager->userResolver();

        if ($resolver === null) {
            $identifier = $user->getAuthIdentifier();

            if (is_int($identifier) || is_string($identifier)) {
                $state->userAttributes = [self::USER_ID_ATTRIBUTE => (string) $identifier];
            }

            return $state->userAttributes;
        }

        try {
            $attributes = $resolver($user);

            if ($attributes instanceof Traversable) {
                $attributes = iterator_to_array($attributes);
            }

            if (! is_array($attributes)) {
                throw new UnexpectedValueException('The OpenTelemetry user resolver must return an iterable attribute map.');
            }

            $state->userAttributes = $attributes;
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            self::logError('OpenTelemetry user-context resolution failed.', ['exception' => $exception]);
        }

        return $state->userAttributes;
    }
}
