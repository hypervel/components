<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Routing\RouteCollectionInterface;
use Symfony\Component\Console\Command\Command;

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

    /**
     * @var null|array<class-string, array<string, array<int, string>>>
     */
    public static ?array $cachedEvents = null;

    /**
     * @var null|list<class-string<Command>>
     */
    public static ?array $cachedCommands = null;
}
