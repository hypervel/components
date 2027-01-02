<?php

declare(strict_types=1);

namespace Hypervel\Passport\Bridge;

use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Passport\Client as ClientModel;
use Hypervel\Passport\ClientRepository as ClientModelRepository;
use Hypervel\Passport\Exceptions\ClientAuthorizationException;
use Hypervel\Passport\PassportCache;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use RuntimeException;
use SensitiveParameter;

use function array_intersect;
use function array_values;

class ClientRepository implements ClientRepositoryInterface
{
    /**
     * Create a new repository instance.
     */
    public function __construct(
        protected ClientModelRepository $clients,
        protected PassportCache $cache,
    ) {
    }

    /**
     * Retrieve an active client entity by its identifier.
     *
     * {@inheritdoc}
     */
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $record = $this->clients->findActive($clientIdentifier);

        if ($record === null) {
            return null;
        }
        if ($record->exists) {
            return $this->fromClientModel($record);
        }

        return new Client(
            // @phpstan-ignore argument.type (League's contracts and stored records give plain strings where a non-empty one is required)
            $clientIdentifier,
            $record->name,
            $record->redirect_uris,
            false,
            $record->provider,
            array_values(array_intersect($record->grant_types, ['authorization_code'])),
            $record->registration_id,
        );
    }

    /**
     * Store the given client if it has not been stored yet.
     */
    public function persistClientEntity(ClientEntityInterface $client): ClientEntityInterface
    {
        $id = $client->getIdentifier();
        if (! $this->clients->isStatelessIdentifier($id) && ! $this->clients->isResolvableIdentifier($id)) {
            return $client;
        }

        return $this->fromClientModel($this->persistClient($client));
    }

    /**
     * Persist an on-demand registration and return its active client model.
     *
     * @internal
     */
    public function persistClient(ClientEntityInterface $client): ClientModel
    {
        $record = $this->clients->findActive($client->getIdentifier());
        if ($record === null || ! Client::matchesModel($client, $record)) {
            throw ClientAuthorizationException::accessDenied('The client could not be resolved.');
        }

        if (! $record->exists) {
            $registrationId = $record->registration_id;
            TokenIssuance::current()?->begin();

            try {
                if (! $record->newQuery()->withSavepointIfNeeded(fn () => $record->save())) {
                    throw new RuntimeException('Client persistence was canceled.');
                }
            } catch (UniqueConstraintViolationException $exception) {
                $record = $record->newQuery()->requireWriter()->where('registration_id', $registrationId)->first()
                    ?? throw ClientAuthorizationException::accessDenied('The client could not be resolved.', previous: $exception);
                $this->cache->forgetClientMemo($record->getKey());
            }

            $record = $this->clients->findActive($record->getKey());
            if ($record === null || $record->registration_id !== $registrationId) {
                throw ClientAuthorizationException::accessDenied('The client could not be resolved.');
            }
        }

        return $record;
    }

    /**
     * Validate the client secret.
     *
     * {@inheritdoc}
     */
    public function validateClient(string $clientIdentifier, #[SensitiveParameter] ?string $clientSecret, ?string $grantType): bool
    {
        $record = $this->clients->findActive($clientIdentifier);

        return $record && ! empty($clientSecret) && $record->secretMatches($clientSecret);
    }

    /**
     * Get the personal access client for the given provider.
     */
    public function getPersonalAccessClientEntity(string $provider): ?ClientEntityInterface
    {
        return $this->fromClientModel(
            $this->clients->personalAccessClient($provider)
        );
    }

    /**
     * Create a new client entity from the given client model instance.
     */
    protected function fromClientModel(ClientModel $model): ClientEntityInterface
    {
        $client = new Client(
            $model->getKey(),
            $model->name,
            $model->redirect_uris,
            $model->confidential(),
            $model->provider,
            $model->grant_types
        );

        // League's refresh-token policy hook receives no client, so keep it on the issuance.
        TokenIssuance::current()?->setClient($client);

        return $client;
    }
}
