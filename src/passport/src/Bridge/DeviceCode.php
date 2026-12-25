<?php

declare(strict_types=1);

namespace Hypervel\Passport\Bridge;

use DateTimeImmutable;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Passport\DeviceCode as DeviceCodeModel;
use League\OAuth2\Server\Entities\DeviceCodeEntityInterface;
use League\OAuth2\Server\Entities\Traits\DeviceCodeTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

use function is_null;

class DeviceCode implements DeviceCodeEntityInterface, Transient
{
    use EntityTrait;
    use DeviceCodeTrait;
    use TokenEntityTrait;

    /** @var null|array<string, list<string>> */
    public ?array $resources = null;

    /** The stored device request supplying extension attributes during browser approval. */
    public ?DeviceCodeModel $model = null;

    /**
     * Create a new device code instance.
     *
     * @param null|non-empty-string $identifier
     * @param null|non-empty-string $userIdentifier
     * @param null|non-empty-string $clientIdentifier
     * @param string[] $scopes
     */
    public function __construct(
        ?string $identifier = null,
        ?string $userIdentifier = null,
        ?string $clientIdentifier = null,
        array $scopes = [],
        bool $userApproved = false,
        ?DateTimeImmutable $lastPolledAt = null,
        ?DateTimeImmutable $expiryDateTime = null,
    ) {
        if (! is_null($identifier)) {
            $this->setIdentifier($identifier);
        }

        if (! is_null($userIdentifier)) {
            $this->setUserIdentifier($userIdentifier);
        }

        if (! is_null($clientIdentifier)) {
            $this->setClient(new Client($clientIdentifier));
        }

        foreach ($scopes as $scope) {
            // @phpstan-ignore argument.type (League's contracts and stored records give plain strings where a non-empty one is required)
            $this->addScope(new Scope($scope));
        }

        if ($userApproved) {
            $this->setUserApproved($userApproved);
        }

        if (! is_null($lastPolledAt)) {
            $this->setLastPolledAt($lastPolledAt);
        }

        if (! is_null($expiryDateTime)) {
            $this->setExpiryDateTime($expiryDateTime);
        }
    }
}
