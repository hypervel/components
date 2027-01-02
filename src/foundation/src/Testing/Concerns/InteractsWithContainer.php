<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Closure;
use Hypervel\Foundation\Testing\DeferredCallbackMode;
use Hypervel\Foundation\Testing\DisabledVite;
use Hypervel\Foundation\Vite;
use Hypervel\Support\Facades\Vite as ViteFacade;
use Mockery;
use Mockery\MockInterface;

trait InteractsWithContainer
{
    /**
     * Register an instance in the container.
     *
     * @template TInstance
     *
     * @param TInstance $instance
     * @return TInstance
     */
    protected function instance(string $abstract, mixed $instance): mixed
    {
        $this->app->instance($abstract, $instance);

        return $instance;
    }

    /**
     * Mock an instance of an object in the container.
     *
     * @template TInstance of object
     *
     * @param class-string<TInstance>|string $abstract
     * @return ($abstract is class-string<TInstance> ? MockInterface&TInstance : MockInterface)
     */
    protected function mock(string $abstract, ?Closure $mock = null): MockInterface
    {
        return $this->instance($abstract, $mock === null ? Mockery::mock($abstract) : Mockery::mock($abstract, $mock));
    }

    /**
     * Mock a partial instance of an object in the container.
     *
     * @template TInstance of object
     *
     * @param class-string<TInstance>|string $abstract
     * @return ($abstract is class-string<TInstance> ? MockInterface&TInstance : MockInterface)
     */
    protected function partialMock(string $abstract, ?Closure $mock = null): MockInterface
    {
        $partial = $mock === null ? Mockery::mock($abstract) : Mockery::mock($abstract, $mock);

        return $this->instance($abstract, $partial->makePartial());
    }

    /**
     * Spy an instance of an object in the container.
     *
     * @template TInstance of object
     *
     * @param class-string<TInstance>|string $abstract
     * @return ($abstract is class-string<TInstance> ? MockInterface&TInstance : MockInterface)
     */
    protected function spy(string $abstract, ?Closure $mock = null): MockInterface
    {
        return $this->instance($abstract, $mock === null ? Mockery::spy($abstract) : Mockery::spy($abstract, $mock));
    }

    /**
     * Instruct the container to forget a previously mocked / spied instance of an object.
     *
     * @return $this
     */
    protected function forgetMock(string $abstract): static
    {
        $this->app->forgetInstance($abstract);

        return $this;
    }

    /**
     * Register a Vite handler that returns empty strings for all assets.
     *
     * @return $this
     */
    protected function withoutVite(): static
    {
        $vite = $this->app->make(Vite::class);
        if (! $vite instanceof DisabledVite) {
            ViteFacade::clearResolvedInstance();
            $this->instance(Vite::class, new DisabledVite($vite));
        }

        return $this;
    }

    /**
     * Restore Vite in the container.
     *
     * @return $this
     */
    protected function withVite(): static
    {
        if ($this->app->resolved(Vite::class) && ($vite = $this->app->make(Vite::class)) instanceof DisabledVite) {
            ViteFacade::clearResolvedInstance();
            $this->instance(Vite::class, $vite->original);
        }

        return $this;
    }

    /**
     * Execute deferred callbacks immediately.
     *
     * @return $this
     */
    protected function withoutDefer(): static
    {
        $this->app->make(DeferredCallbackMode::class)->immediate = true;

        return $this;
    }

    /**
     * Restore deferred callbacks.
     *
     * @return $this
     */
    protected function withDefer(): static
    {
        if ($this->app->resolved(DeferredCallbackMode::class)) {
            $this->app->make(DeferredCallbackMode::class)->immediate = false;
        }

        return $this;
    }
}
