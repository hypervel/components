<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Integration\ModelViolations;

use Exception;
use Hypervel\Database\Eloquent\MassAssignmentException;
use Hypervel\Database\Eloquent\Model;

use function get_class;
use function sprintf;

class DiscardedAttributeViolationReporter extends ModelViolationReporter
{
    /**
     * Get the context data for the violation.
     *
     * @return array<string, string>
     */
    protected function getViolationContext(Model $model, string $property): array
    {
        return [
            'attribute' => $property,
            'kind' => 'discarded_attribute',
        ];
    }

    /**
     * Get the exception representing the violation.
     */
    protected function getViolationException(Model $model, string $property): Exception
    {
        return new MassAssignmentException(sprintf(
            'Add [%s] to fillable property to allow mass assignment on [%s].',
            $property,
            get_class($model)
        ));
    }
}
