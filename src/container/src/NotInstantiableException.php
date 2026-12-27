<?php

declare(strict_types=1);

namespace Hypervel\Container;

use Hypervel\Contracts\Container\BindingResolutionException;

/**
 * @internal
 */
class NotInstantiableException extends BindingResolutionException
{
    /**
     * Identify the failed target so variadic injection can distinguish a missing type from a broken dependency.
     */
    public function __construct(public readonly string $concrete, string $message)
    {
        parent::__construct($message);
    }
}
