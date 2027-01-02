<?php

declare(strict_types=1);

namespace Hypervel\Auth;

use Closure;
use Hypervel\Contracts\Auth\Authenticatable as UserContract;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Hashing\Hasher as HasherContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionResolverInterface;
use SensitiveParameter;

use function array_filter;
use function hash_equals;
use function is_array;
use function is_null;
use function is_string;
use function str_contains;

class DatabaseUserProvider implements UserProvider
{
    /**
     * Create a new database user provider.
     *
     * Cached providers should receive a resolver because a concrete pooled
     * connection is returned to its pool when the owning coroutine ends.
     */
    public function __construct(
        protected ConnectionInterface|ConnectionResolverInterface $connection,
        protected HasherContract $hasher,
        protected string $table,
        protected ?string $connectionName = null,
    ) {
        ConnectionName::requireWritable($connection instanceof ConnectionResolverInterface
            ? $connectionName
            : $connection->getNameWithReadWriteType());
    }

    /**
     * Get the database connection.
     */
    protected function getConnection(): ConnectionInterface
    {
        if ($this->connection instanceof ConnectionResolverInterface) {
            return $this->connection->connection(
                $this->connectionName ?? ConnectionName::requireWritable($this->connection->getDefaultConnection())
            );
        }

        return $this->connection;
    }

    /**
     * Retrieve a user by their unique identifier.
     */
    public function retrieveById(mixed $identifier): ?UserContract
    {
        $user = $this->getConnection()->table($this->table)->useWritePdo()->find($identifier);

        return $this->getGenericUser($user);
    }

    /**
     * Retrieve a user by their unique identifier and "remember me" token.
     */
    public function retrieveByToken(mixed $identifier, #[SensitiveParameter] string $token): ?UserContract
    {
        $user = $this->getGenericUser(
            $this->getConnection()->table($this->table)->useWritePdo()->find($identifier)
        );

        return $user && $user->getRememberToken() && hash_equals($user->getRememberToken(), $token)
            ? $user
            : null;
    }

    /**
     * Update the "remember me" token for the given user in storage.
     */
    public function updateRememberToken(UserContract $user, #[SensitiveParameter] string $token): void
    {
        $this->getConnection()->table($this->table)
            ->where($user->getAuthIdentifierName(), $user->getAuthIdentifier())
            ->update([$user->getRememberTokenName() => $token]);
    }

    /**
     * Retrieve a user by the given credentials.
     */
    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?UserContract
    {
        $credentials = array_filter(
            $credentials,
            fn ($key) => ! is_string($key) || ! str_contains($key, 'password'),
            ARRAY_FILTER_USE_KEY
        );

        if (empty($credentials)) {
            return null;
        }

        // First we will add each credential element to the query as a where clause.
        // Then we can execute the query and, if we found a user, return it in a
        // generic "user" object that will be utilized by the Guard instances.
        $connection = $this->getConnection();
        $query = $connection->table($this->table)->useWritePdo();

        foreach ($credentials as $key => $value) {
            if (is_array($value) || $value instanceof Arrayable) {
                $query->whereIn($key, $value);
            } elseif ($value instanceof Closure) {
                $value($query);
            } else {
                $query->where($key, $value);
            }
        }

        // Now we are ready to execute the query to see if we have a user matching
        // the given credentials. If not, we will just return null and indicate
        // that there are no matching users from the given credential arrays.
        $user = CredentialLookup::shouldIsolate($connection)
            ? $connection->transaction(static fn (): mixed => $query->first())
            : $query->first();

        return $this->getGenericUser($user);
    }

    /**
     * Get the generic user.
     */
    protected function getGenericUser(mixed $user): ?GenericUser
    {
        if (! is_null($user)) {
            return new GenericUser((array) $user);
        }

        return null;
    }

    /**
     * Validate a user against the given credentials.
     */
    public function validateCredentials(UserContract $user, #[SensitiveParameter] array $credentials): bool
    {
        if (! is_string($plain = $credentials['password'] ?? null)) {
            return false;
        }

        if (is_null($hashed = $user->getAuthPassword())) {
            return false;
        }

        return $this->hasher->check($plain, $hashed);
    }

    /**
     * Rehash the user's password if required and supported.
     *
     * @param GenericUser $user
     */
    public function rehashPasswordIfRequired(UserContract $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        if (! $this->hasher->needsRehash($user->getAuthPassword()) && ! $force) {
            return;
        }

        $hash = $this->hasher->make($credentials['password']);

        $this->getConnection()->table($this->table)
            ->where($user->getAuthIdentifierName(), $user->getAuthIdentifier())
            ->update([$user->getAuthPasswordName() => $hash]);

        $user->{$user->getAuthPasswordName()} = $hash;
    }
}
