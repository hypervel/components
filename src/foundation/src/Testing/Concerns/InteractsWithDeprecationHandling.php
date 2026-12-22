<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Closure;
use ErrorException;

use function error_reporting;
use function get_error_handler;
use function in_array;
use function restore_error_handler;
use function set_error_handler;

trait InteractsWithDeprecationHandling
{
    /**
     * The original deprecation handler.
     */
    protected mixed $originalDeprecationHandler = null;

    /**
     * The handler that converts deprecations into test failures.
     */
    protected ?Closure $testDeprecationHandler = null;

    /**
     * Restore deprecation handling.
     *
     * @return $this
     */
    protected function withDeprecationHandling(): static
    {
        if ($this->testDeprecationHandler !== null && get_error_handler() === $this->testDeprecationHandler) {
            restore_error_handler();
            $this->originalDeprecationHandler = null;
        }

        return $this;
    }

    /**
     * Disable deprecation handling for the test.
     *
     * @return $this
     *
     * @throws ErrorException
     */
    protected function withoutDeprecationHandling(): static
    {
        $this->testDeprecationHandler ??= static function (int $level, string $message, string $file = '', int $line = 0): bool {
            if (in_array($level, [E_DEPRECATED, E_USER_DEPRECATED], true) || (error_reporting() & $level)) {
                throw new ErrorException($message, 0, $level, $file, $line);
            }

            return false;
        };

        if (get_error_handler() !== $this->testDeprecationHandler) {
            $this->originalDeprecationHandler = set_error_handler($this->testDeprecationHandler);
        }

        return $this;
    }
}
