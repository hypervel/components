<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Pipeline;

use Closure;
use Hypervel\Support\Attributes\BootOnly;

interface Hub
{
    /**
     * Define the default named pipeline.
     *
     * The callback persists on a shared Hub for the worker lifetime and runs on
     * every subsequent pipe() call without a name; per-request registration races across coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function defaults(Closure $callback): void;

    /**
     * Define a new named pipeline.
     *
     * The callback persists on a shared Hub for the worker lifetime and runs on
     * every subsequent pipe() call for this name; per-request registration races across coroutines.
     */
    #[BootOnly(whenShared: true)]
    public function pipeline(string $name, Closure $callback): void;

    /**
     * Send an object through one of the available pipelines.
     */
    public function pipe(mixed $object, ?string $pipeline = null): mixed;
}
