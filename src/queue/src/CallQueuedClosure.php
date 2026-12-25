<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Closure;
use Hypervel\Bus\Batchable;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Bus\Dispatchable;
use Laravel\SerializableClosure\SerializableClosure;
use ReflectionFunction;
use Throwable;

use function basename;
use function is_null;

class CallQueuedClosure implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * The name assigned to the job.
     */
    public ?string $name = null;

    /**
     * The callbacks that should be executed on failure.
     *
     * @var array<int, callable>
     */
    public array $failureCallbacks = [];

    /**
     * Indicate if the job should be deleted when models are missing.
     */
    // @phpstan-ignore hypervel.legacyQueueProperty (public property; removing it would leave assignments to it without declared storage)
    public bool $deleteWhenMissingModels = true;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public SerializableClosure $closure
    ) {
    }

    /**
     * Create a new job instance.
     */
    public static function create(Closure $job): static
    {
        return new static(new SerializableClosure($job));
    }

    /**
     * Execute the job.
     */
    public function handle(Container $container): void
    {
        $container->call($this->closure->getClosure(), ['job' => $this]);
    }

    /**
     * Add a callback to be executed if the job fails.
     *
     * @return $this
     */
    public function onFailure(callable $callback): static
    {
        $this->failureCallbacks[] = $callback instanceof Closure
            ? new SerializableClosure($callback)
            : $callback;

        return $this;
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $e): void
    {
        foreach ($this->failureCallbacks as $callback) {
            $callback($e);
        }
    }

    /**
     * Get the display name for the queued job.
     */
    public function displayName(): string
    {
        $reflection = new ReflectionFunction($this->closure->getClosure());

        $prefix = is_null($this->name) ? '' : "{$this->name} - ";

        // @phpstan-ignore argument.type (serializable closures have source files)
        return $prefix . 'Closure (' . basename($reflection->getFileName()) . ':' . $reflection->getStartLine() . ')';
    }

    /**
     * Assign a name to the job.
     *
     * @return $this
     */
    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }
}
