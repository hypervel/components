<?php

declare(strict_types=1);

namespace Hypervel\Http\Middleware;

use Closure;
use Hypervel\Http\Exceptions\PostTooLargeException;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

use function ini_get;
use function is_numeric;
use function strtoupper;
use function substr;

class ValidatePostSize
{
    /**
     * Handle an incoming request.
     *
     * @throws PostTooLargeException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $max = $this->getPostMaxSize();

        if ($max > 0 && $request->server('CONTENT_LENGTH') > $max) {
            throw new PostTooLargeException('The POST data is too large.');
        }

        return $next($request);
    }

    /**
     * Determine the server 'post_max_size' as bytes.
     */
    protected function getPostMaxSize(): int
    {
        if (is_numeric($postMaxSize = ini_get('post_max_size'))) {
            return (int) $postMaxSize;
        }

        // @phpstan-ignore argument.type (post_max_size is a core setting)
        $metric = strtoupper(substr($postMaxSize, -1));

        $postMaxSize = (int) $postMaxSize;

        return match ($metric) {
            'K' => $postMaxSize * 1024,
            'M' => $postMaxSize * 1048576,
            'G' => $postMaxSize * 1073741824,
            default => $postMaxSize,
        };
    }
}
