<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources\JsonApi\Exceptions;

use RuntimeException;

use function get_debug_type;
use function sprintf;

class ResourceIdentificationException extends RuntimeException
{
    /**
     * Create an exception indicating we were unable to determine the resource ID for the given resource.
     */
    public static function attemptingToDetermineIdFor(mixed $resource): self
    {
        $resourceType = get_debug_type($resource);

        return new self(sprintf(
            'Unable to resolve resource object ID for [%s].',
            $resourceType
        ));
    }

    /**
     * Create an exception indicating we were unable to determine the resource type for the given resource.
     */
    public static function attemptingToDetermineTypeFor(mixed $resource): self
    {
        $resourceType = get_debug_type($resource);

        return new self(sprintf(
            'Unable to resolve resource object type for [%s].',
            $resourceType
        ));
    }
}
