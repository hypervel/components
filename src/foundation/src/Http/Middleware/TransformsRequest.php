<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Http\Middleware;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Http\Exceptions\PostTooLargeException;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\ParameterBag;

use function is_array;
use function is_string;
use function strlen;

class TransformsRequest
{
    protected const string KEY_BYTES_CONTEXT_KEY = '__foundation.transforms_request.key_bytes';

    /**
     * The maximum cumulative size of the keys processed per request, in bytes.
     */
    protected int $maxKeyBytes = 20 * 1024 * 1024;

    /**
     * The cumulative size of the keys processed for the current request.
     */
    protected int $keyBytes {
        // Middleware instances are shared; custom transforms can yield during request processing.
        get => CoroutineContext::get(self::KEY_BYTES_CONTEXT_KEY, 0);
        set {
            CoroutineContext::set(self::KEY_BYTES_CONTEXT_KEY, $value);
        }
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $this->keyBytes = 0;

        $this->clean($request);

        return $next($request);
    }

    /**
     * Clean the request's data.
     */
    protected function clean(Request $request): void
    {
        $this->cleanParameterBag($request->query);

        if (($body = $this->bodyParameters($request)) !== null) {
            $this->cleanParameterBag($body);
        }
    }

    /**
     * Transform only strings, counting key bytes locally across both bags.
     *
     * This skips cleanParameterBag(), cleanArray(), cleanValue() and the
     * coroutine-local keyBytes property, so subclasses use clean() by default.
     */
    protected function cleanStrings(Request $request): void
    {
        $keyBytes = 0;

        if ($request->query->count() > 0) {
            $this->cleanStringBag($request->query, $keyBytes);
        }

        $body = $this->bodyParameters($request);

        if ($body !== null && $body->count() > 0) {
            $this->cleanStringBag($body, $keyBytes);
        }
    }

    /**
     * Get the request body parameters to clean after the query string.
     */
    private function bodyParameters(Request $request): ?ParameterBag
    {
        if ($request->isJson()) {
            return $request->json();
        }

        return $request->request !== $request->query ? $request->request : null;
    }

    /**
     * Clean the data in the parameter bag.
     */
    protected function cleanParameterBag(ParameterBag $bag): void
    {
        if ($bag->count() === 0) {
            return;
        }

        $this->replaceParameters($bag, $this->cleanArray($bag->all()));
    }

    /**
     * Clean the strings in a nonempty parameter bag.
     */
    private function cleanStringBag(ParameterBag $bag, int &$keyBytes): void
    {
        $this->replaceParameters($bag, $this->cleanStringsInArray($bag->all(), $keyBytes));
    }

    /**
     * Avoid rebuilding and validating every entry in an unchanged input bag.
     *
     * @param array<array-key, mixed> $cleaned
     */
    private function replaceParameters(ParameterBag $bag, array $cleaned): void
    {
        if (! $bag instanceof InputBag || $cleaned !== $bag->all()) {
            $bag->replace($cleaned);
        }
    }

    /**
     * Clean the data in the given array.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    protected function cleanArray(array $data, string $keyPrefix = ''): array
    {
        $prefixLength = strlen($keyPrefix);
        $keyBytes = $this->keyBytes;

        // Charge the array before transforming values, keeping context lookups out of the per-key loop.
        foreach ($data as $key => $value) {
            $keyBytes += $prefixLength + strlen((string) $key);

            if ($keyBytes > $this->maxKeyBytes) {
                $this->keyBytes = $keyBytes;

                throw new PostTooLargeException('The cumulative size of the input keys is too large.');
            }
        }

        $this->keyBytes = $keyBytes;

        foreach ($data as $key => $value) {
            $cleaned = $this->cleanValue($keyPrefix . $key, $value);

            // Avoid copying arrays when none of their values have changed...
            if ($cleaned !== $value) {
                $data[$key] = $cleaned;
            }
        }

        return $data;
    }

    /**
     * Count every input path while transforming string values in one pass.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function cleanStringsInArray(array $data, int &$keyBytes, string $keyPrefix = ''): array
    {
        $prefixLength = strlen($keyPrefix);

        foreach ($data as $key => $value) {
            $keyBytes += $prefixLength + strlen((string) $key);

            if ($keyBytes > $this->maxKeyBytes) {
                throw new PostTooLargeException('The cumulative size of the input keys is too large.');
            }

            if (is_array($value)) {
                $cleaned = $this->cleanStringsInArray($value, $keyBytes, $keyPrefix . $key . '.');
            } elseif (is_string($value)) {
                $cleaned = $this->transform($keyPrefix . $key, $value);
            } else {
                continue;
            }

            if ($cleaned !== $value) {
                $data[$key] = $cleaned;
            }
        }

        return $data;
    }

    /**
     * Clean the given value.
     */
    protected function cleanValue(string $key, mixed $value): mixed
    {
        if (is_array($value)) {
            return $this->cleanArray($value, $key . '.');
        }

        return $this->transform($key, $value);
    }

    /**
     * Transform the given value.
     */
    protected function transform(string $key, mixed $value): mixed
    {
        return $value;
    }
}
