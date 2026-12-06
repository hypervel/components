<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Resolution;

use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;

final readonly class DomainRole
{
    public const string LANDLORD_NAME = 'landlord';

    /**
     * Create a domain role.
     */
    public function __construct(
        public string $name,
        public string $guard,
        public bool $requiresTenant,
        public ?string $session,
        public string $resolver,
        public ?int $port,
        public string $onUnresolved,
        public DomainCanonicalBehavior $canonicalDefault,
    ) {
    }

    /**
     * Determine whether this is the landlord role.
     */
    public function isLandlord(): bool
    {
        return $this->name === self::LANDLORD_NAME;
    }
}
