<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Attributes;

use Attribute;
use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Testbench\Contracts\Attributes\Actionable;
use Hypervel\Testbench\Foundation\Env;

use function call_user_func;

/**
 * Skips the test if the required environment variable is missing.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class RequiresEnv implements Actionable
{
    /**
     * Construct a new attribute.
     */
    public function __construct(
        public readonly string $key,
        public readonly ?string $message = null
    ) {
    }

    /**
     * Handle the attribute.
     *
     * @param Closure(string, array<int, mixed>):void $action
     */
    public function handle(ApplicationContract $app, Closure $action): mixed
    {
        $message = $this->message ?? "Missing required environment variable `{$this->key}`";

        if (Env::has($this->key) === false) {
            call_user_func($action, 'markTestSkipped', [$message]);
        }

        return null;
    }
}
