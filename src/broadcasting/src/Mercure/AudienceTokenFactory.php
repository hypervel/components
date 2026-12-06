<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting\Mercure;

use Closure;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;

use function array_key_exists;

class AudienceTokenFactory implements TokenFactoryInterface
{
    /**
     * Create a token factory with a request-aware default audience.
     *
     * @param Closure(): string $audienceResolver
     */
    public function __construct(
        protected TokenFactoryInterface $factory,
        protected Closure $audienceResolver,
    ) {
    }

    /**
     * Create a token, preserving any audience supplied by the caller.
     */
    public function create(array $grants = [], array $additionalClaims = []): string
    {
        if (! array_key_exists('aud', $additionalClaims)) {
            $additionalClaims['aud'] = $this->getAudience();
        }

        return $this->factory->create($grants, $additionalClaims);
    }

    /**
     * Get the current default audience for token creation and cache identity.
     */
    public function getAudience(): string
    {
        return ($this->audienceResolver)();
    }
}
