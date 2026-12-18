<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Support\Attributes\BootOnly;

class ConvertEmptyStringsToNull extends TransformsRequest
{
    /**
     * All of the registered skip callbacks.
     *
     * @var array<int, callable>
     */
    protected static array $skipCallbacks = [];

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        foreach (static::$skipCallbacks as $callback) {
            if ($callback($request)) {
                return $next($request);
            }
        }

        if (static::class !== self::class) {
            return parent::handle($request, $next);
        }

        $this->cleanStrings($request);

        return $next($request);
    }

    /**
     * Transform the given value.
     */
    protected function transform(string $key, mixed $value): mixed
    {
        return $value === '' ? null : $value;
    }

    /**
     * Register a callback that instructs the middleware to be skipped.
     *
     * Skip callbacks persist in a static property for the worker lifetime
     * and run on every subsequent request.
     */
    #[BootOnly]
    public static function skipWhen(Closure $callback): void
    {
        static::$skipCallbacks[] = $callback;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$skipCallbacks = [];
    }
}
