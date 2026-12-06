<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Exceptions;

use Exception;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Database\Eloquent\Model;

use function get_debug_type;

class CouldNotLogActivity extends Exception
{
    /**
     * Create an exception for a missing causer identifier.
     */
    public static function couldNotDetermineUser(int|string $id): self
    {
        return new self("Could not determine a user with identifier `{$id}`.");
    }

    /**
     * Create an exception for an invalid causer resolver result.
     */
    public static function invalidCauserResolverResult(mixed $result): self
    {
        return new self(
            'The causer resolver must return an Eloquent model, integer, string, or null; '
            . get_debug_type($result) . ' returned.',
        );
    }

    /**
     * Create an exception for a non-Eloquent authenticated causer.
     */
    public static function invalidAuthenticatedCauser(string $guard, Authenticatable $causer): self
    {
        return new self(
            "The [{$guard}] auth guard returned [" . get_debug_type($causer)
            . ']; activity causers must be Eloquent models.',
        );
    }

    /**
     * Create an exception for a failed activity write.
     */
    public static function activityCouldNotBePersisted(): self
    {
        return new self('Could not persist the activity.');
    }

    /**
     * Create an exception when refresh-before-logging has no active transaction.
     */
    public static function refreshBeforeLoggingRequiresTransaction(Model $subject): self
    {
        return new self(
            'Refreshing [' . $subject::class . '] before activity logging requires an active transaction. '
            . 'Use saveOrFail() for saves, or wrap the write, including restore(), in DB::transaction().',
        );
    }

    /**
     * Create an exception when an activity subject cannot be refreshed.
     */
    public static function subjectCouldNotBeRefreshed(Model $subject): self
    {
        return new self('Could not refresh activity subject [' . $subject::class . '].');
    }

    /**
     * Create an exception when a buffer is flushed inside its activity transaction.
     */
    public static function activityBufferCannotBeFlushedDuringTransaction(): self
    {
        return new self(
            'The activity buffer cannot be flushed while its database connection has an active transaction.',
        );
    }
}
