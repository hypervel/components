<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use function func_get_args;
use function is_array;

class ControllerMiddlewareOptions
{
    /**
     * The middleware options.
     *
     * @var array<string, mixed>
     */
    protected array $options;

    /**
     * Create a new middleware option instance.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(array &$options)
    {
        $this->options = &$options;
    }

    /**
     * Set the controller methods the middleware should apply to.
     *
     * @param array<int, string>|string $methods
     * @return $this
     */
    public function only(array|string $methods): static
    {
        $this->options['only'] = is_array($methods) ? $methods : func_get_args();

        return $this;
    }

    /**
     * Set the controller methods the middleware should exclude.
     *
     * @param array<int, string>|string $methods
     * @return $this
     */
    public function except(array|string $methods): static
    {
        $this->options['except'] = is_array($methods) ? $methods : func_get_args();

        return $this;
    }
}
