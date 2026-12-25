<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use BadMethodCallException;
use Error;
use SensitiveParameter;

use function preg_match;
use function sprintf;

trait ForwardsCalls
{
    /**
     * Forward a method call to the given object.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    protected function forwardCallTo(mixed $object, string $method, #[SensitiveParameter] array $parameters): mixed
    {
        try {
            return $object->{$method}(...$parameters);
        } catch (Error|BadMethodCallException $e) {
            $pattern = '~^Call to undefined method (?P<class>[^:]+)::(?P<method>[^\(]+)\(\)$~';

            if (! preg_match($pattern, $e->getMessage(), $matches)) {
                throw $e;
            }

            if ($matches['class'] !== $object::class
                || $matches['method'] !== $method) {
                throw $e;
            }

            static::throwBadMethodCallException($method);
        }
    }

    /**
     * Forward a method call to the given object, returning $this if the forwarded call returned itself.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    protected function forwardDecoratedCallTo(mixed $object, string $method, #[SensitiveParameter] array $parameters): mixed
    {
        $result = $this->forwardCallTo($object, $method, $parameters);

        return $result === $object ? $this : $result;
    }

    /**
     * Throw a bad method call exception for the given method.
     *
     * @throws BadMethodCallException
     */
    protected static function throwBadMethodCallException(string $method): never
    {
        throw new BadMethodCallException(sprintf(
            'Call to undefined method %s::%s()',
            static::class,
            $method
        ));
    }
}
