<?php

declare(strict_types=1);

namespace Hypervel\Queue\Middleware;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Laravel\SerializableClosure\SerializableClosure;
use Throwable;

use function call_user_func;
use function is_array;

class FailOnException
{
    /**
     * The truth-test callback to determine if the job should fail.
     *
     * @var Closure(Throwable, mixed): bool
     */
    protected Closure $callback;

    /**
     * Create a middleware instance.
     *
     * @param array<array-key, class-string<Throwable>>|(Closure(Throwable, mixed): bool) $callback
     */
    public function __construct(Closure|array $callback)
    {
        if (is_array($callback)) {
            $callback = $this->failForExceptions($callback);
        }

        $this->callback = $callback;
    }

    /**
     * Indicate that the job should fail if it encounters the given exceptions.
     *
     * @param array<array-key, class-string<Throwable>> $exceptions
     * @return Closure(Throwable, mixed): bool
     */
    protected function failForExceptions(array $exceptions): Closure
    {
        return static function (Throwable $throwable) use ($exceptions) {
            // Keep this loop to avoid an extra callback per item.
            foreach ($exceptions as $exception) {
                if ($throwable instanceof $exception) {
                    return true;
                }
            }

            return false;
        };
    }

    /**
     * Mark the job as failed if an exception is thrown that passes a truth-test callback.
     *
     * @throws Throwable
     */
    public function handle(mixed $job, callable $next): mixed
    {
        try {
            return $next($job);
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            if (call_user_func($this->callback, $e, $job) === true
                && ! ($job->job ?? null)?->isReleased()) {
                $job->fail($e);
            }

            throw $e;
        }
    }

    /**
     * Prepare the middleware for serialization.
     *
     * @return array{callback: SerializableClosure}
     */
    public function __serialize(): array
    {
        return ['callback' => new SerializableClosure($this->callback)];
    }

    /**
     * Restore the middleware after serialization.
     *
     * @param array{callback: SerializableClosure} $data
     */
    public function __unserialize(array $data): void
    {
        $this->callback = $data['callback']->getClosure();
    }
}
