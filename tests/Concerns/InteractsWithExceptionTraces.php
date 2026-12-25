<?php

declare(strict_types=1);

namespace Hypervel\Tests\Concerns;

use Closure;
use PHPUnit\Framework\AssertionFailedError;
use SensitiveParameter;
use Throwable;

use function array_walk_recursive;
use function ini_set;
use function is_string;
use function str_contains;

trait InteractsWithExceptionTraces
{
    /**
     * Assert that the exception thrown by the callback exposes the secret in no trace argument.
     */
    protected function assertTraceArgumentsHide(#[SensitiveParameter] string $secret, Closure $callback): Throwable
    {
        $exception = null;
        $ignoreArguments = ini_set('zend.exception_ignore_args', '0');

        try {
            $callback();
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (Throwable $exception) {
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArguments);
        }

        $this->assertNotNull($exception, 'The callback did not throw.');

        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            foreach ($current->getTrace() as $frame) {
                $arguments = $frame['args'] ?? [];

                array_walk_recursive($arguments, function (mixed $argument) use ($secret, $frame): void {
                    $this->assertFalse(
                        is_string($argument) && str_contains($argument, $secret),
                        'The secret is visible in the arguments of ' . ($frame['class'] ?? '') . '::' . $frame['function'] . '().',
                    );
                });
            }
        }

        return $exception;
    }
}
