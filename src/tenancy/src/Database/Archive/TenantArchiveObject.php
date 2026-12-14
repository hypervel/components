<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Tenancy\Exceptions\TenantImportException;

use function array_all;
use function explode;
use function ltrim;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcmp;
use function strlen;
use function substr;

final readonly class TenantArchiveObject
{
    /**
     * Create an archive-object path.
     */
    private function __construct(
        public string $group,
        public string $path,
        public int $sequence,
    ) {
    }

    /**
     * Create a deterministic archive-object path.
     */
    public static function create(
        string $group,
        int $sequence,
    ): self {
        self::ensureGroupIsValid($group);

        if ($sequence < 1) {
            throw TenantImportException::invalidArchive(
                'archive object path facts are invalid',
            );
        }

        $path = sprintf(
            '%s/%019d.ndjson',
            $group,
            $sequence,
        );

        return new self($group, $path, $sequence);
    }

    /**
     * Parse an exact package-owned path, or return null for unrelated content.
     */
    public static function tryFromPath(
        string $group,
        string $path,
    ): ?self {
        self::ensureGroupIsValid($group);

        $prefix = "{$group}/";

        if (! str_starts_with($path, $prefix)) {
            return null;
        }

        $name = substr($path, strlen($prefix));

        if (
            preg_match('/^([0-9]{19})\.ndjson$/D', $name, $matches)
                !== 1
        ) {
            return null;
        }

        return new self(
            $group,
            $path,
            self::parseInteger($matches[1], $path),
        );
    }

    /**
     * Ensure an archive-object group is path-safe.
     */
    public static function ensureGroupIsValid(string $group): void
    {
        if (
            $group === ''
            || str_starts_with($group, '/')
            || str_ends_with($group, '/')
            || str_contains($group, '\\')
            || ! array_all(
                explode('/', $group),
                static fn (string $segment): bool => $segment !== ''
                    && $segment !== '.'
                    && $segment !== '..',
            )
        ) {
            throw TenantImportException::invalidArchive(
                "archive object group [{$group}] is invalid",
            );
        }
    }

    /**
     * Parse a positive decimal integer without losing precision.
     */
    private static function parseInteger(
        string $value,
        string $path,
    ): int {
        $value = ltrim($value, '0');
        $maximum = (string) PHP_INT_MAX;

        if (
            $value === ''
            || strlen($value) > strlen($maximum)
            || (
                strlen($value) === strlen($maximum)
                && strcmp($value, $maximum) > 0
            )
        ) {
            throw TenantImportException::invalidArchive(
                "archive object path [{$path}] exceeds the supported integer range",
            );
        }

        return (int) $value;
    }
}
