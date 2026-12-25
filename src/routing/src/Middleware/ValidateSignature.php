<?php

declare(strict_types=1);

namespace Hypervel\Routing\Middleware;

use Closure;
use Hypervel\Http\Request;
use Hypervel\Routing\Exceptions\InvalidSignatureException;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Symfony\Component\HttpFoundation\Response;

use function array_merge;
use function array_shift;
use function array_unique;
use function array_values;
use function implode;

class ValidateSignature
{
    /**
     * The names of the parameters that should be ignored.
     *
     * @var array<int, string>
     */
    protected array $ignore = [];

    /**
     * The globally ignored parameters.
     *
     * @var list<string>
     */
    protected static array $neverValidate = [];

    /**
     * Specify that the URL signature is for a relative URL.
     *
     * @param array<int, string>|string $ignore
     */
    public static function relative(array|string $ignore = []): string
    {
        $ignore = Arr::wrap($ignore);

        return static::class . ':' . implode(',', empty($ignore) ? ['relative'] : ['relative', ...$ignore]);
    }

    /**
     * Specify that the URL signature is for an absolute URL.
     *
     * @param array<int, string>|string $ignore
     */
    public static function absolute(array|string $ignore = []): string
    {
        $ignore = Arr::wrap($ignore);

        return empty($ignore)
            ? static::class
            : static::class . ':' . implode(',', $ignore);
    }

    /**
     * Handle an incoming request.
     *
     * @throws InvalidSignatureException
     */
    public function handle(Request $request, Closure $next, string ...$args): Response
    {
        // @phpstan-ignore argument.type (the pipeline passes middleware parameters by position)
        [$relative, $ignore] = $this->parseArguments($args);

        if ($request->hasValidSignatureWhileIgnoring($ignore, ! $relative)) {
            return $next($request);
        }

        throw new InvalidSignatureException;
    }

    /**
     * Parse the additional arguments given to the middleware.
     *
     * @param list<string> $args
     * @return array{bool, list<string>}
     */
    protected function parseArguments(array $args): array
    {
        $relative = ! empty($args) && $args[0] === 'relative';

        if ($relative) {
            array_shift($args);
        }

        // Laravel also reads an $except property from subclasses written for its older application skeletons.
        return [$relative, array_merge($this->ignore, $args, static::$neverValidate)];
    }

    /**
     * Indicate that the given parameters should be ignored during signature validation.
     *
     * The list persists in a static property for the worker lifetime and
     * applies to every subsequent request.
     *
     * @param array<int, string>|string $parameters
     */
    #[BootOnly]
    public static function except(array|string $parameters): void
    {
        static::$neverValidate = array_values(array_unique(
            array_merge(static::$neverValidate, Arr::wrap($parameters))
        ));
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$neverValidate = [];
    }
}
