<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Exceptions;

use Closure;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Traits\ReflectsClosures;
use Throwable;

use function is_a;

class ReportableHandler
{
    use ReflectsClosures;

    private readonly Closure $callback;

    public private(set) bool $skipDefaultLog = false;

    public function __construct(callable $callback)
    {
        $this->callback = $callback(...);
    }

    /**
     * Invoke the handler.
     *
     * @param array<array-key, mixed> $context
     */
    public function __invoke(Throwable $e, array $context = []): void
    {
        ($this->callback)($e, $context);
    }

    /**
     * Determine if the callback handles the given exception.
     */
    public function handles(Throwable $e): bool
    {
        foreach ($this->firstClosureParameterTypes($this->callback) as $type) {
            if (is_a($e, $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Skip default logging for matching exceptions. Other reporters still run.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function withoutDefaultLogging(): static
    {
        $this->skipDefaultLog = true;

        return $this;
    }
}
