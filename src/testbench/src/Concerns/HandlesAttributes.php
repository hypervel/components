<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Concerns;

use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Support\Collection;
use Hypervel\Testbench\Contracts\Attributes\Actionable;
use Hypervel\Testbench\Contracts\Attributes\Invokable;
use Hypervel\Testbench\Features\FeaturesCollection;

/**
 * Handles parsing and executing test method attributes.
 *
 * @internal
 */
trait HandlesAttributes
{
    /**
     * Parse and execute test method attributes of a specific type.
     *
     * Note: Attributes are already executed automatically via setUpTheTestEnvironmentUsingTestCase().
     * This method is for internal use by the testing infrastructure.
     *
     * @internal
     *
     * @param class-string $attribute
     * @return FeaturesCollection<int, mixed>
     */
    protected function parseTestMethodAttributes(ApplicationContract $app, string $attribute): FeaturesCollection
    {
        $results = new FeaturesCollection;

        foreach ($this->resolvePhpUnitAttributes()->get($attribute, []) as $instance) {
            $result = match (true) {
                $instance instanceof Invokable => $instance($app),
                $instance instanceof Actionable => $instance->handle(
                    $app,
                    fn (Closure|string $method, array $parameters) => $method instanceof Closure
                        ? $method(...$parameters)
                        : $this->{$method}(...$parameters)
                ),
                default => null,
            };

            if ($result) {
                $results->push($result);
            }
        }

        return $results;
    }

    /**
     * Resolve PHPUnit method attributes.
     *
     * @return Collection<class-string, Collection<int, object>>
     */
    abstract protected function resolvePhpUnitAttributes(): Collection;
}
