<?php

declare(strict_types=1);

namespace Hypervel\Passport\Bridge;

use Hypervel\Database\UniqueConstraintViolationException;
use Hypervel\Passport\DeviceCode as DeviceCodeModel;
use Hypervel\Passport\Passport;
use Hypervel\Support\Facades\Date;
use League\OAuth2\Server\Entities\DeviceCodeEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\DeviceCodeRepositoryInterface;

use function array_intersect;
use function array_map;
use function is_null;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function strtoupper;

class DeviceCodeRepository implements DeviceCodeRepositoryInterface
{
    use PersistsTokens;

    /**
     * Create a new device code entity.
     *
     * {@inheritdoc}
     */
    public function getNewDeviceCode(): DeviceCodeEntityInterface
    {
        return new DeviceCode;
    }

    /**
     * Persist a device code, approval or poll timestamp.
     *
     * {@inheritdoc}
     */
    public function persistDeviceCode(DeviceCodeEntityInterface $deviceCodeEntity): void
    {
        if (! is_null($deviceCodeEntity->getUserIdentifier())) {
            $issuance = TokenIssuance::current();

            $updated = Passport::deviceCode()->newQuery()
                ->whereKey($deviceCodeEntity->getIdentifier())
                ->whereNull('user_id')
                ->where('revoked', false)
                ->where('expires_at', '>', Date::now())
                ->update([
                    ...($issuance?->attributes() ?? []),
                    'user_id' => $deviceCodeEntity->getUserIdentifier(),
                    'resources' => $issuance?->resources,
                    // League's device entity cannot replace its original scope set after partial approval.
                    'scopes' => $issuance->approvedScopes ?? array_map(
                        static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
                        $deviceCodeEntity->getScopes(),
                    ),
                    'user_approved_at' => $deviceCodeEntity->getUserApproved() ? Date::now() : null,
                ]);

            if ($updated === 0) {
                throw OAuthServerException::invalidRequest('user_code');
            }
        } elseif (! is_null($deviceCodeEntity->getLastPolledAt())) {
            // League returns authorization_pending or slow_down after this write; rolling it back would erase the polling limit.
            Passport::deviceCode()->newQuery()->whereKey($deviceCodeEntity->getIdentifier())->update([
                'last_polled_at' => $deviceCodeEntity->getLastPolledAt(),
            ]);
        } else {
            $code = Passport::deviceCode()->forceFill([
                'id' => $deviceCodeEntity->getIdentifier(),
                'user_id' => null,
                'client_id' => $deviceCodeEntity->getClient()->getIdentifier(),
                'user_code' => $deviceCodeEntity->getUserCode(),
                'scopes' => $deviceCodeEntity->getScopes(),
                'resources' => TokenIssuance::current()?->resources,
                'revoked' => false,
                'user_approved_at' => null,
                'last_polled_at' => null,
                'expires_at' => $deviceCodeEntity->getExpiryDateTime(),
            ]);

            $this->persistNewDeviceCode($code);
        }
    }

    /**
     * Persist a device code, translating collisions that League can retry.
     */
    protected function persistNewDeviceCode(DeviceCodeModel $code): void
    {
        try {
            $code->newQuery()->withSavepointIfNeeded(fn () => $this->saveToken($code));
        } catch (UniqueConstraintViolationException $exception) {
            if (! $this->isDeviceCodeCollision($code, $exception)) {
                throw $exception;
            }

            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
    }

    /**
     * Determine whether the failed insert collided on a regenerated device identifier.
     */
    protected function isDeviceCodeCollision(DeviceCodeModel $code, UniqueConstraintViolationException $exception): bool
    {
        $connection = $code->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($code->getTable());

        // A model observer can fail on another table with an identically named column.
        if (! str_starts_with($exception->getSql(), 'insert into ' . $table . ' ')) {
            return false;
        }

        $failedColumns = $exception->columns;

        if ($failedColumns === [] && $exception->index !== null) {
            // Schema inspection normalizes index names to lowercase.
            $indexName = strtolower($exception->index);

            foreach ($connection->getSchemaBuilder()->getIndexes($code->getTable()) as $index) {
                if ($index['name'] === $indexName) {
                    $failedColumns = $index['columns'];

                    break;
                }
            }
        }

        return array_intersect([$code->getKeyName(), 'user_code'], $failedColumns) !== [];
    }

    /**
     * Retrieve a device code entity by its identifier.
     *
     * {@inheritdoc}
     */
    public function getDeviceCodeEntityByDeviceCode(string $deviceCode): ?DeviceCodeEntityInterface
    {
        $code = Passport::deviceCode();
        $issuance = TokenIssuance::current();

        if ($issuance?->isTokenRequest()) {
            TokenIssuance::ensureRedemptionAllowed($code->getConnection());
        }

        $record = $code->newQuery()->requireWriter()->whereKey($deviceCode)->where('revoked', false)->first();
        $issuance?->setGrant($record);

        return $record ? $this->fromDeviceCodeModel($record) : null;
    }

    /**
     * Get the device code entity by the given user code.
     */
    public function getDeviceCodeEntityByUserCode(string $userCode): ?DeviceCodeEntityInterface
    {
        $record = $this->findByUserCode($userCode);

        return $record ? $this->fromDeviceCodeModel($record) : null;
    }

    /**
     * Find a live device code awaiting a user's decision.
     */
    public function findByUserCode(string $userCode): ?DeviceCodeModel
    {
        return Passport::deviceCode()->newQuery()
            ->requireWriter()
            ->where('user_code', strtoupper(str_replace('-', '', $userCode)))
            ->whereNull('user_id')
            ->where('expires_at', '>', Date::now())
            ->where('revoked', false)
            ->first();
    }

    /**
     * Revoke a device code.
     *
     * {@inheritdoc}
     */
    public function revokeDeviceCode(string $codeId): void
    {
        $code = Passport::deviceCode();

        if (! TokenIssuance::current()?->hasClaimed($code, $codeId)) {
            $code->newQuery()->whereKey($codeId)->update(['revoked' => true]);
        }
    }

    /**
     * Determine whether a device code has been revoked.
     *
     * {@inheritdoc}
     */
    public function isDeviceCodeRevoked(string $codeId): bool
    {
        $record = TokenIssuance::current()?->grant;

        if ($record instanceof DeviceCodeModel && $record->getKey() === $codeId) {
            return $record->revoked;
        }

        return Passport::deviceCode()->newQuery()->requireWriter()->whereKey($codeId)->where('revoked', false)->doesntExist();
    }

    /**
     * Create a new device code entity from the given device code model instance.
     */
    protected function fromDeviceCodeModel(DeviceCodeModel $model): DeviceCodeEntityInterface
    {
        $entity = new DeviceCode(
            $model->getKey(),
            // @phpstan-ignore argument.type (League's contracts and stored records give plain strings where a non-empty one is required)
            $model->user_id === null ? null : (string) $model->user_id,
            // @phpstan-ignore argument.type (League's contracts and stored records give plain strings where a non-empty one is required)
            $model->client_id,
            $model->scopes,
            ! is_null($model->user_approved_at),
            $model->last_polled_at?->toDateTimeImmutable(),
            $model->expires_at?->toDateTimeImmutable()
        );
        $entity->resources = $model->resources;
        $entity->model = $model;

        return $entity;
    }
}
