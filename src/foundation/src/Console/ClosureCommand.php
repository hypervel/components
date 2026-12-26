<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use BadMethodCallException;
use Closure;
use Hypervel\Console\Command;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Support\Facades\Schedule;
use Hypervel\Support\RebindsCallbacksToSelf;
use Hypervel\Support\Traits\ForwardsCalls;
use ReflectionFunction;

use function array_merge;

/**
 * @mixin Event
 */
class ClosureCommand extends Command
{
    use ForwardsCalls;
    use RebindsCallbacksToSelf;

    /**
     * Create a new command instance.
     */
    public function __construct(
        string $signature,
        protected Closure $callback
    ) {
        $this->signature = $signature;

        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $inputs = array_merge($this->input->getArguments(), $this->input->getOptions());

        $parameters = [];

        foreach ((new ReflectionFunction($this->callback))->getParameters() as $parameter) {
            if (isset($inputs[$parameter->getName()])) {
                $parameters[$parameter->getName()] = $inputs[$parameter->getName()];
            }
        }

        return (int) $this->hypervel->call(
            // @phpstan-ignore argument.type (an anonymous closure can be bound to its command)
            $this->bindCallbackToSelf($this->callback),
            $parameters
        );
    }

    /**
     * Set the description for the command.
     *
     * @return $this
     */
    public function purpose(string $description): static
    {
        return $this->describe($description);
    }

    /**
     * Set the description for the command.
     *
     * @return $this
     */
    public function describe(string $description): static
    {
        $this->setDescription($description);

        return $this;
    }

    /**
     * Create a new scheduled event for the command.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function schedule(array $parameters = []): Event
    {
        // @phpstan-ignore argument.type (the constructor sets the name from the signature)
        return Schedule::command($this->name, $parameters);
    }

    /**
     * Dynamically proxy calls to a new scheduled event.
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardCallTo($this->schedule(), $method, $parameters);
    }
}
