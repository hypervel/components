<?php

declare(strict_types=1);

namespace Hypervel\Database;

use InvalidArgumentException;

use function str_contains;
use function str_ends_with;
use function strlen;
use function substr;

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

        // Laravel's ::direct suffix is intentionally omitted. Hypervel uses
        // normal named connections plus migrations_connection for pooler paths.
        if (str_ends_with($name, '::direct')) {
            throw new InvalidArgumentException(
                'Database connection suffix [::direct] is not supported. Configure a direct connection and use migrations_connection instead.'
            );
        }

        return new self($name, $name);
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
