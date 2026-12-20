<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Attributes;

use Attribute;
use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Testbench\Contracts\Attributes\Actionable;

use function call_user_func;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class ResolvesHypervel implements Actionable
{
    /**
     * Construct a new attribute.
     */
    public function __construct(
        public readonly Closure|string $method
    ) {
    }

    /**
     * Handle the attribute.
     */
    public function handle(ApplicationContract $app, Closure $action): mixed
    {
        call_user_func($action, $this->method, [$app]);

        return null;
    }
}
