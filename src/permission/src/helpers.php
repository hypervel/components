<?php

declare(strict_types=1);

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Permission\Guard;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\Permission\Support\Config;

use function Hypervel\Support\enum_value;

if (! function_exists('getModelForGuard')) {
    /**
     * Get the model class for a guard.
     *
     * @return null|class-string<Model>
     */
    function getModelForGuard(string $guard): ?string
    {
        return Guard::getModelForGuard($guard);
    }
}

if (! function_exists('setPermissionsTeamId')) {
    /**
     * Set the current permissions team id.
     */
    function setPermissionsTeamId(int|string|Model|null $id): void
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($id);
    }
}

if (! function_exists('getPermissionsTeamId')) {
    /**
     * Get the current permissions team id.
     */
    function getPermissionsTeamId(): int|string|null
    {
        return app(PermissionRegistrar::class)->getPermissionsTeamId();
    }
}

if (! function_exists('runOnAnotherTeam')) {
    /**
     * Run a callback within another team's context, then restore the original context.
     */
    function runOnAnotherTeam(int|string|Model $team, Model&Authenticatable $user, callable $callback): mixed
    {
        $teamModel = Config::teamModel();

        if ($team instanceof Model && ! ($team instanceof $teamModel)) {
            throw new InvalidArgumentException('The team must be an instance of the configured team model.');
        }

        $teamId = $team instanceof Model ? enum_value($team->getKey()) : $team;

        if (! $teamModel::query()->whereKey($teamId)->exists()) {
            throw new InvalidArgumentException("Team with ID {$teamId} does not exist.");
        }

        $registrar = app(PermissionRegistrar::class);
        $currentTeam = $registrar->getPermissionsTeamId();

        try {
            $registrar->setPermissionsTeamId($teamId);
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $registrar->forgetWildcardPermissionIndex($user);

            return $callback();
        } finally {
            $registrar->setPermissionsTeamId($currentTeam);
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $registrar->forgetWildcardPermissionIndex($user);
        }
    }
}
