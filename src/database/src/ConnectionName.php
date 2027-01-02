<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Hypervel\Contracts\Config\Repository;
use InvalidArgumentException;

use function is_array;
use function str_contains;
use function str_ends_with;
use function strlen;
use function substr;
use function trim;

final readonly class ConnectionName
{
    public const string READ = 'read';

    public const string WRITE = 'write';

    /**
     * Create a new parsed connection name instance.
     *
     * @param null|'read'|'write' $role
     */
    public function __construct(
        public string $requested,
        public string $base,
        public ?string $role = null
    ) {
    }

    /**
     * Parse a database connection name.
     */
    public static function parse(string $name): self
    {
        // Most names are plain, and every suffix below contains this separator.
        if (! str_contains($name, '::')) {
            return new self($name, $name);
        }

        foreach ([self::READ, self::WRITE] as $role) {
            $suffix = '::' . $role;

            if (str_ends_with($name, $suffix)) {
                return new self($name, substr($name, 0, -strlen($suffix)), $role);
            }
        }

        if (str_ends_with($name, '::direct')) {
            throw new InvalidArgumentException(
                'Database connection suffix [::direct] is not supported. Configure a direct connection and use migrations_connection instead.'
            );
        }

        return new self($name, $name);
    }

    /**
     * A name like primary.read must not select the read endpoint of primary.
     *
     * @return array<string, mixed>
     */
    public function configuration(Repository $config): array
    {
        $record = $config->array('database.connections', [])[$this->base]
            ?? throw new InvalidArgumentException("Database connection [{$this->base}] not configured.");

        if (! is_array($record)) {
            throw new InvalidArgumentException("Database connection [{$this->base}] must be an array.");
        }

        return $record;
    }

    /**
     * Even forced writer reads on a ::read alias can run against a replica.
     *
     * @internal
     * @return ($name is null ? null : string)
     */
    public static function requireWritable(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        if (trim($name) === '') {
            throw new InvalidArgumentException('The database connection name cannot be blank. Use null for the default connection.');
        }

        if (str_ends_with($name, '::' . self::READ)) {
            $base = self::parse($name)->base;
            throw new InvalidArgumentException(
                "Database connection [{$name}] cannot be used here. Use [{$base}] or [{$base}::write]. "
                . "Inside usingConnection(), select [{$base}] and use usingReadPdo() for replica queries."
            );
        }

        return $name;
    }

    /**
     * Remove the write role when comparing model identities.
     *
     * Read aliases remain distinct because they can select another endpoint.
     *
     * @return ($name is null ? null : string)
     */
    public static function withoutWriteType(?string $name): ?string
    {
        $suffix = '::' . self::WRITE;

        return $name !== null && str_ends_with($name, $suffix)
            ? substr($name, 0, -strlen($suffix))
            : $name;
    }

    /**
     * Determine if the parsed name requests the read side.
     */
    public function isRead(): bool
    {
        return $this->role === self::READ;
    }

    /**
     * Determine if the parsed name requests the write side.
     */
    public function isWrite(): bool
    {
        return $this->role === self::WRITE;
    }
}
