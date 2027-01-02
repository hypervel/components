<?php

declare(strict_types=1);

namespace Hypervel\Database\Migrations;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\ConnectionName;
use Hypervel\Database\ConnectionScope;
use InvalidArgumentException;

use function array_key_exists;
use function gettype;
use function is_array;
use function is_string;
use function sprintf;
use function trim;

/**
 * Route DDL to a session-capable connection without losing the caller's writer role.
 */
final readonly class MigrationTarget
{
    public function __construct(
        private Repository $config,
        private ConnectionScope $scope,
    ) {
    }

    public function resolve(?string $name = null): string
    {
        $name ??= $this->scope->override()
            ?? $this->config->nullableString('database.default', null);

        if ($name === null || trim($name) === '') {
            throw new InvalidArgumentException('Migration connection name cannot be empty. Pass null to use the default and set database.default to a connection name.');
        }

        return self::fromConnections($name, $this->config->array('database.connections', []));
    }

    /**
     * @internal also used by offline schema analysis
     * @param array<array-key, mixed> $connections
     */
    public static function fromConnections(string $name, array $connections): string
    {
        $source = ConnectionName::parse(ConnectionName::requireWritable($name));
        $target = self::redirect($source->base, $connections);
        if ($target === null) {
            return $name;
        }

        $terminal = self::redirect($target->base, $connections);
        if ($terminal !== null && $terminal->base !== $target->base) {
            throw new InvalidArgumentException(
                "Database connection [{$name}] routes migrations to [{$target->requested}], but [{$target->requested}] routes migrations to [{$terminal->requested}]. Migration connections must resolve directly to a terminal connection."
            );
        }

        return $source->isWrite() || $target->isWrite() || $terminal?->isWrite()
            ? $target->base . '::write'
            : $target->base;
    }

    /** @param array<array-key, mixed> $connections */
    private static function redirect(string $name, array $connections): ?ConnectionName
    {
        $record = $connections[$name] ?? [];
        if (! is_array($record)) {
            throw new InvalidArgumentException("Database connection [{$name}] must be an array.");
        }

        if (! array_key_exists('migrations_connection', $record)) {
            return null;
        }

        $target = $record['migrations_connection'];
        if (! is_string($target)) {
            throw new InvalidArgumentException(sprintf(
                'Configuration value for key [database.connections.%s.migrations_connection] must be a string, %s given.',
                $name,
                gettype($target)
            ));
        }
        if (trim($target) === '') {
            throw new InvalidArgumentException("The migrations_connection value for database connection [{$name}] cannot be empty.");
        }

        return ConnectionName::parse(ConnectionName::requireWritable($target));
    }
}
