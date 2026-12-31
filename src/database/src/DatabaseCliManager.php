<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Hypervel\Support\Attributes\BootOnly;
use SensitiveParameter;

class DatabaseCliManager
{
    /**
     * The registered database client resolvers.
     *
     * @var array<string, callable(array<string, mixed>): DatabaseCliConfiguration>
     */
    protected array $extensions = [];

    /**
     * Register a database client resolver.
     *
     * The resolver persists on the auto-singleton manager for the worker
     * lifetime and applies to every subsequent database CLI session.
     *
     * @param callable(array<string, mixed>): DatabaseCliConfiguration $resolver
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $driver, callable $resolver): void
    {
        $this->extensions[$driver] = $resolver;
    }

    /** @internal */
    public function hasResolver(string $driver): bool
    {
        return isset($this->extensions[$driver]);
    }

    /**
     * Resolve a registered database client configuration.
     *
     * @param array<string, mixed> $connection
     */
    public function resolve(#[SensitiveParameter] array $connection): ?DatabaseCliConfiguration
    {
        if (! $this->hasResolver($connection['driver'])) {
            return null;
        }

        return ($this->extensions[$connection['driver']])($connection);
    }
}
