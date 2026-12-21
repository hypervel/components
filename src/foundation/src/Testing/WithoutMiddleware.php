<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Exception;

use function method_exists;

trait WithoutMiddleware
{
    /**
     * Prevent all middleware from being executed for this test class.
     *
     * @throws Exception
     */
    public function disableMiddlewareForAllTests(): void
    {
        if (method_exists($this, 'withoutMiddleware')) {
            $this->withoutMiddleware();
        } else {
            throw new Exception('Unable to disable middleware. MakesHttpRequests trait not used.');
        }
    }
}
