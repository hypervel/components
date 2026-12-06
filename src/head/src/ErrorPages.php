<?php

declare(strict_types=1);

namespace Hypervel\Head;

use Closure;
use Hypervel\Head\Routing\RouteAttributeParser;
use Hypervel\Support\Attributes\BootOnly;

use function array_keys;

class ErrorPages
{
    protected HeadData $defaults;

    /** @var array<int, HeadData> */
    protected array $statuses = [];

    /**
     * Create the error page definitions.
     *
     * @param Closure(callable(HeadBuilder): mixed): HeadData $define
     */
    public function __construct(
        protected TagRegistry $registry,
        protected Closure $define,
    ) {
        $this->defaults = new HeadData;
    }

    /**
     * Define head metadata for every error page, using either named
     * route-attribute values or a single head builder callback.
     *
     * On the shared manager's error pages, these defaults apply to every request in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function defaults(mixed ...$head): static
    {
        $this->defaults = $this->apply($this->defaults, $head);

        return $this;
    }

    /**
     * Define head metadata for a specific error status, using either named
     * route-attribute values or a single head builder callback.
     *
     * On the shared manager's error pages, these definitions apply to every request in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function status(int $status, mixed ...$head): static
    {
        $this->statuses[$status] = $this->apply(new HeadData, $head);

        return $this;
    }

    /**
     * Get the merged error head data for a status, or null when none is defined.
     */
    public function forStatus(int $status): ?HeadData
    {
        if (! isset($this->statuses[$status]) && $this->defaults->isEmpty()) {
            return null;
        }

        return $this->defaults->merge($this->statuses[$status] ?? new HeadData);
    }

    /**
     * Apply a callback or route attributes to the given head data.
     *
     * @param array<int|string, mixed> $head
     */
    protected function apply(HeadData $base, array $head): HeadData
    {
        if (array_keys($head) === [0] && $head[0] instanceof Closure) {
            return $base->merge(($this->define)($head[0]));
        }

        return RouteAttributeParser::apply($base, RouteAttributeParser::arguments($head), $this->registry);
    }
}
