<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Exceptions;

use function sprintf;

class NoMockResponseFoundException extends SaloonException
{
    /**
     * Create a missing mock response exception.
     */
    public function __construct(string $url)
    {
        parent::__construct(sprintf('Saloon was unable to guess a mock response for your request [%s], consider using a wildcard url mock or a connector mock.', $url));
    }
}
