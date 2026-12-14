<?php

declare(strict_types=1);

namespace Hypervel\Auth;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\PostgresConnection;
use SensitiveParameter;

/**
 * Scope recoverable credential lookups so failed built-in PostgreSQL queries
 * roll back a savepoint without aborting an enclosing transaction.
 */
final readonly class CredentialLookup implements NonCopyableContext
{
    private const string SCOPE_CONTEXT_KEY = '__auth.isolated_credential_lookup';

    /**
     * Create a new isolation scope marker.
     */
    private function __construct()
    {
    }

    /**
     * Retrieve a user while isolating built-in PostgreSQL credential queries inside active transactions.
     *
     * @param array<string, mixed> $credentials
     */
    public static function isolated(UserProvider $provider, #[SensitiveParameter] array $credentials): ?Authenticatable
    {
        if (CoroutineContext::has(self::SCOPE_CONTEXT_KEY)) {
            return $provider->retrieveByCredentials($credentials);
        }

        CoroutineContext::set(self::SCOPE_CONTEXT_KEY, new self);

        try {
            return $provider->retrieveByCredentials($credentials);
        } finally {
            CoroutineContext::forget(self::SCOPE_CONTEXT_KEY);
        }
    }

    /**
     * Determine whether the current built-in credential query should run inside a PostgreSQL savepoint.
     */
    public static function shouldIsolate(ConnectionInterface $connection): bool
    {
        return $connection instanceof PostgresConnection
            && $connection->transactionLevel() > 0
            && CoroutineContext::has(self::SCOPE_CONTEXT_KEY);
    }
}
