<?php

declare(strict_types=1);

namespace Hypervel\Di\Aop;

use Closure;
use Hypervel\Di\Exceptions\Exception;
use Hypervel\Support\ClassMetadataCache;
use ReflectionMethod;
use SensitiveParameter;
use Throwable;

use function is_string;

class ProceedingJoinPoint
{
    public mixed $result;

    public ?Closure $pipe = null;

    /** @var array{keys: array<string, mixed>, order?: list<string>, variadic?: string} */
    public array $arguments;

    /**
     * Create an invocation of an intercepted method.
     *
     * The original method receives the `keys` map and reads its parameters from it by name.
     *
     * @param Closure(array<string, mixed>): mixed $originalMethod
     * @param class-string $className
     * @param array{keys?: array<string, mixed>, order?: list<string>, variadic?: string} $arguments
     */
    public function __construct(
        public Closure $originalMethod,
        public string $className,
        public string $methodName,
        #[SensitiveParameter]
        array $arguments,
        protected readonly ?object $instance
    ) {
        // A forwarding closure may take the map by reference, so it needs a variable even for an empty call.
        $arguments['keys'] ??= [];
        $this->arguments = $arguments;
    }

    /**
     * Delegate to the next aspect in the chain.
     *
     * An aspect may call this again after it throws, to retry the rest of the chain.
     * Calling it again after it has returned is not supported.
     */
    public function process(): mixed
    {
        $closure = $this->pipe;
        if (! $closure instanceof Closure) {
            throw new Exception('The pipe is not instanceof \Closure');
        }

        try {
            return $closure($this);
        } catch (Throwable $throwable) {
            // Inner links have already advanced the pipe. Point it back at this aspect's
            // continuation so the aspect can call process() again after a failure.
            $this->pipe = $closure;

            throw $throwable;
        }
    }

    /**
     * Process the original method, bypassing remaining aspects.
     */
    public function processOriginalMethod(): mixed
    {
        $this->pipe = null;

        return ($this->originalMethod)($this->arguments['keys']);
    }

    /**
     * Get the ordered arguments array for the original method call.
     *
     * @return array<array-key, mixed>
     */
    public function getArguments(): array
    {
        $result = [];

        foreach ($this->arguments['order'] ?? [] as $order) {
            if (($this->arguments['variadic'] ?? '') !== $order) {
                $result[] = &$this->arguments['keys'][$order];

                continue;
            }

            if (! isset($this->arguments['keys'][$order])) {
                continue;
            }

            foreach ($this->arguments['keys'][$order] as $key => &$value) {
                if (is_string($key)) {
                    $result[$key] = &$value;
                } else {
                    $result[] = &$value;
                }
            }

            unset($value);
        }

        return $result;
    }

    /**
     * Get the reflection method for the intercepted method.
     */
    public function getReflectMethod(): ReflectionMethod
    {
        return ClassMetadataCache::reflectMethod(
            $this->className,
            $this->methodName
        );
    }

    /**
     * Get the object instance whose method was intercepted.
     */
    public function getInstance(): ?object
    {
        return $this->instance;
    }
}
