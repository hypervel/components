<?php

declare(strict_types=1);

namespace Hypervel\Socialite\Testing;

use Closure;
use Hypervel\Socialite\Contracts\Factory;
use Hypervel\Socialite\Contracts\Provider;
use Hypervel\Socialite\Contracts\User as UserContract;
use UnitEnum;

use function Hypervel\Support\enum_value;

class SocialiteFake implements Factory
{
    /**
     * The fake provider instances.
     *
     * @var array<string, FakeProvider>
     */
    protected array $providers = [];

    /**
     * Create a new Socialite fake instance.
     */
    public function __construct(
        protected Factory $factory
    ) {
    }

    /**
     * Get a provider implementation.
     */
    public function driver(UnitEnum|string|null $driver = null): Provider
    {
        if ($driver instanceof UnitEnum) {
            $driver = (string) enum_value($driver);
        }

        if ($driver !== null && isset($this->providers[$driver])) {
            return $this->providers[$driver];
        }

        return $this->factory->driver($driver);
    }

    /**
     * Register a fake user for the given driver.
     *
     * @return $this
     */
    public function fake(string $driver, UserContract|Closure|null $user = null): static
    {
        $resolver = function () use ($driver) {
            return $this->factory->driver($driver);
        };

        $this->providers[$driver] = new FakeProvider($driver, $resolver, $user);

        return $this;
    }
}
