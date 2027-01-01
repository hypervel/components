<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Configuration;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;

final class Routing
{
    public const string DEFAULT_API_PREFIX = 'api';

    public private(set) string $apiPrefix = self::DEFAULT_API_PREFIX;

    private bool $configured = false;

    private ?Closure $loader = null;

    /** @var list<Closure> */
    private array $beforeLoadingRoutes = [];

    #[BootOnly]
    public function configure(?Closure $loader, string $apiPrefix = self::DEFAULT_API_PREFIX): void
    {
        if ($this->configured) {
            throw new InvalidArgumentException('Combine all route options in one withRouting() call.');
        }

        $this->configured = true;
        $this->loader = $loader;
        $this->apiPrefix = $apiPrefix;
    }

    /**
     * Run after providers have registered their patterns and before application
     * routes, in registration order. Cached routes already include these routes.
     */
    #[BootOnly]
    public function beforeLoadingRoutes(Closure $callback): void
    {
        $this->beforeLoadingRoutes[] = $callback;
    }

    #[BootOnly]
    public function load(Application $app): void
    {
        foreach ($this->beforeLoadingRoutes as $callback) {
            $app->call($callback);
        }

        if ($this->loader !== null) {
            $app->call($this->loader);
        }
    }
}
