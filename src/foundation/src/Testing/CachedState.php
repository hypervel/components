<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Routing\RouteCollectionInterface;

/**
 * @phpstan-import-type CompiledRouteAttributes from RouteCollectionInterface
 */
class CachedState
{
    /**
     * @var null|array{compiled: array<int, mixed>, attributes: array<array-key, CompiledRouteAttributes>}
     */
    public static ?array $cachedRoutes = null;

    /**
     * @var null|array<string, mixed>
     */
    public static ?array $cachedConfig = null;
}
