<?php

declare(strict_types=1);

namespace Hypervel\Passport\Bridge;

use Hypervel\Contracts\Container\Transient;
use Hypervel\Passport\Client as ClientModel;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

use function in_array;

class Client implements ClientEntityInterface, Transient
{
    use ClientTrait;
    use EntityTrait;

    /**
     * Create a new client instance.
     *
     * @param non-empty-string $identifier
     * @param string[] $redirectUri
     * @param array<int, string> $grantTypes
     */
    public function __construct(
        string $identifier,
        ?string $name = null,
        array $redirectUri = [],
        bool $isConfidential = false,
        public ?string $provider = null,
        public array $grantTypes = [],
        public private(set) ?string $registrationId = null,
    ) {
        $this->setIdentifier($identifier);

        $this->name = $name ?? '';

        $this->isConfidential = $isConfidential;
        $this->redirectUri = $redirectUri;
    }

    /**
     * Preserve the approved redirect when binding the request to its stored client.
     */
    public function withStoredIdentifier(string $identifier): static
    {
        $client = clone $this;
        // @phpstan-ignore argument.type (League's contracts and stored records give plain strings where a non-empty one is required)
        $client->setIdentifier($identifier);
        $client->registrationId = null;

        return $client;
    }

    /**
     * Bind a pending request to a stored client or a registration awaiting its first approval.
     *
     * @return array{client_id: string}|array{registration_id: string}
     * @internal
     */
    public static function pendingIdentity(ClientEntityInterface $client): array
    {
        return $client instanceof self && $client->registrationId !== null
            ? ['registration_id' => $client->registrationId]
            : ['client_id' => $client->getIdentifier()];
    }

    /**
     * Determine if the entity still refers to the resolved client.
     *
     * @internal
     */
    public static function matchesModel(ClientEntityInterface $entity, ClientModel $model): bool
    {
        return $entity instanceof self && $entity->registrationId !== null
            ? $entity->registrationId === $model->registration_id
            : $model->exists && $entity->getIdentifier() === $model->getKey();
    }

    /**
     * Determine whether the client supports the grant type.
     *
     * {@inheritdoc}
     */
    public function supportsGrantType(string $grantType): bool
    {
        return in_array($grantType, $this->grantTypes, true);
    }
}
