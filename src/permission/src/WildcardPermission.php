<?php

declare(strict_types=1);

namespace Hypervel\Permission;

use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Contracts\Wildcard;
use Hypervel\Permission\Exceptions\WildcardPermissionNotProperlyFormatted;
use Hypervel\Support\Collection;

use function array_key_exists;
use function array_shift;
use function explode;
use function strval;

class WildcardPermission implements Wildcard
{
    public const string WILDCARD_TOKEN = '*';

    /** @var non-empty-string */
    public const string PART_DELIMITER = '.';

    /** @var non-empty-string */
    public const string SUBPART_DELIMITER = ',';

    /**
     * Create a new wildcard permission matcher.
     */
    public function __construct(protected Model $record)
    {
    }

    /**
     * Get the wildcard permission index.
     */
    public function getIndex(): array
    {
        // @phpstan-ignore method.notFound (the record uses HasPermissions)
        return $this->indexPermissions($this->record->getAllPermissions());
    }

    /**
     * Get the wildcard index of the record's denied permissions.
     */
    public function getDeniedIndex(): array
    {
        // @phpstan-ignore method.notFound (the record uses HasPermissions)
        return $this->indexPermissions($this->record->getDeniedPermissions());
    }

    /**
     * Build a wildcard index of the given permissions, keyed by guard.
     *
     * @param Collection<array-key, Model> $permissions
     * @return array<string, array<string, mixed>>
     */
    protected function indexPermissions(Collection $permissions): array
    {
        $index = [];

        foreach ($permissions as $permission) {
            $guard = Guard::getRoleOrPermissionGuard($permission);
            $name = $permission->getAttribute('name') ?? throw new MissingAttributeException($permission, 'name');
            $index[$guard] = $this->buildIndex(
                $index[$guard] ?? [],
                explode(static::PART_DELIMITER, $name),
                $name,
            );
        }

        return $index;
    }

    /**
     * Build the wildcard permission index.
     *
     * @param array<string, mixed> $index
     * @param array<int, string> $parts
     * @return array<string, mixed>
     */
    protected function buildIndex(array $index, array $parts, string $permission): array
    {
        if ($parts === []) {
            $index[''] = true;

            return $index;
        }

        $part = array_shift($parts);

        // A plain segment splits into one part, so it needs no separate recursive branch.
        $subParts = explode(static::SUBPART_DELIMITER, $part);

        foreach ($subParts as $subPart) {
            if (blank($subPart)) {
                throw WildcardPermissionNotProperlyFormatted::create($permission);
            }

            $index[$subPart] = $this->buildIndex(
                $index[$subPart] ?? [],
                $parts,
                $permission,
            );
        }

        return $index;
    }

    /**
     * Determine if the wildcard permission implies another permission.
     */
    public function implies(string $permission, string $guardName, array $index): bool
    {
        if (! array_key_exists($guardName, $index)) {
            return false;
        }

        $permission = explode(static::PART_DELIMITER, $permission);

        return $this->checkIndex($permission, $index[$guardName]);
    }

    /**
     * Check the permission against the wildcard index.
     *
     * @param array<int, string> $permission
     * @param array<string, mixed> $index
     */
    protected function checkIndex(array $permission, array $index): bool
    {
        if (array_key_exists(strval(null), $index)) {
            return true;
        }

        if (empty($permission)) {
            return false;
        }

        $firstPermission = array_shift($permission);

        if (
            array_key_exists($firstPermission, $index)
            && $this->checkIndex($permission, $index[$firstPermission])
        ) {
            return true;
        }

        if (array_key_exists(static::WILDCARD_TOKEN, $index)) {
            return $this->checkIndex($permission, $index[static::WILDCARD_TOKEN]);
        }

        return false;
    }
}
