<?php

declare(strict_types=1);

namespace Hypervel\Routing\Exceptions;

use Exception;
use Hypervel\Routing\Route;
use Hypervel\Support\Str;

use function count;
use function implode;
use function sprintf;

class UrlGenerationException extends Exception
{
    /**
     * Create a new exception for missing route parameters.
     *
     * @param array<int, string> $parameters
     */
    public static function forMissingParameters(Route $route, array $parameters = []): static
    {
        $parameterLabel = Str::plural('parameter', count($parameters));

        $message = sprintf(
            'Missing required %s for [Route: %s] [URI: %s]',
            $parameterLabel,
            $route->getName(),
            $route->uri()
        );

        if ($parameters !== []) {
            $message .= sprintf(' [Missing %s: %s]', $parameterLabel, implode(', ', $parameters));
        }

        $message .= '.';

        return new static($message);
    }
}
