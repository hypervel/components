<?php

declare(strict_types=1);

namespace Hypervel\Permission;

use Hypervel\Context\CoroutineContext;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Contracts\PermissionsTeamResolver;

use function Hypervel\Support\enum_value;

class DefaultTeamResolver implements PermissionsTeamResolver
{
    protected const string TEAM_ID_CONTEXT_KEY = '__permission.team_id';

    /**
     * Set the current permissions team id.
     */
    public function setPermissionsTeamId(int|string|Model|null $id): void
    {
        if ($id instanceof Model) {
            $model = $id;
            $id = enum_value($model->getKey());

            if ($id === null) {
                throw new MissingAttributeException($model, $model->getKeyName());
            }
        }

        CoroutineContext::set(self::TEAM_ID_CONTEXT_KEY, $id);
    }

    /**
     * Get the current permissions team id.
     */
    public function getPermissionsTeamId(): int|string|null
    {
        return CoroutineContext::get(self::TEAM_ID_CONTEXT_KEY);
    }
}
