<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Exceptions;

use Exception;
use Hypervel\ActivityLog\Contracts\Activity;
use Hypervel\Database\Eloquent\Model;

use function get_debug_type;

class InvalidConfiguration extends Exception
{
    /**
     * Create an exception for an invalid activity model class.
     */
    public static function modelIsNotValid(string $className): self
    {
        return new self(
            "The configured activity model [{$className}] must be a concrete ["
            . Model::class . '] model implementing [' . Activity::class
            . '] with no required constructor parameters.',
        );
    }

    /**
     * Create an exception for an activity model without a created-at column.
     */
    public static function activityModelDoesNotHaveCreatedAtColumn(string $className): self
    {
        return new self(
            "The configured activity model [{$className}] does not define a created-at column.",
        );
    }

    /**
     * Create an exception for cleaning an activity model without a primary key.
     */
    public static function activityModelDoesNotHavePrimaryKey(string $className): self
    {
        return new self("Cleaning the activity log requires a primary key on [{$className}].");
    }

    /**
     * Create an exception for an invalid activity action class.
     */
    public static function actionIsNotValid(string $className, string $expectedBaseClass): self
    {
        return new self(
            "The configured action [{$className}] must be a concrete subclass of [{$expectedBaseClass}].",
        );
    }

    /**
     * Create an exception for an invalid activity action binding.
     */
    public static function actionBindingIsNotValid(
        string $className,
        string $expectedBaseClass,
        mixed $resolved,
    ): self {
        return new self(
            "The container binding for [{$className}] must resolve to [{$expectedBaseClass}]; "
            . get_debug_type($resolved) . ' returned.',
        );
    }

    /**
     * Create an exception when a buffered activity changes its persistence target.
     */
    public static function activityBufferTargetChanged(
        string $activityClass,
        string $expectedConnection,
        string $expectedTable,
        ?string $actualConnection,
        string $actualTable,
    ): self {
        $actualConnection ??= '<unnamed>';

        return new self(
            "Buffered activity [{$activityClass}] targets connection [{$actualConnection}] "
            . "and table [{$actualTable}], but this buffer owns connection [{$expectedConnection}] "
            . "and table [{$expectedTable}].",
        );
    }
}
