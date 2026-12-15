<?php

declare(strict_types=1);

namespace Hypervel\Queue\Jobs;

use function is_array;
use function is_scalar;
use function is_string;
use function unserialize;

final class JobContext
{
    /**
     * The payload key carrying dehydrated log context.
     *
     * Uses Laravel's payload key for cross-framework queue interoperability.
     */
    public const string PAYLOAD_KEY = 'illuminate:log:context';

    /**
     * Prevent construction of this static utility.
     */
    private function __construct()
    {
    }

    /**
     * Read and decode one scalar entry from a job payload's visible log context.
     *
     * @param array<string, mixed> $payload
     */
    public static function value(array $payload, string $key): bool|float|int|string|null
    {
        return self::decode($payload, 'data', $key);
    }

    /**
     * Read and decode one scalar entry from a job payload's hidden log context.
     *
     * @param array<string, mixed> $payload
     */
    public static function hidden(array $payload, string $key): bool|float|int|string|null
    {
        return self::decode($payload, 'hidden', $key);
    }

    /**
     * Decode one serialized scalar entry without instantiating classes.
     *
     * @param array<string, mixed> $payload
     */
    private static function decode(array $payload, string $section, string $key): bool|float|int|string|null
    {
        $context = $payload[self::PAYLOAD_KEY] ?? null;

        if (! is_array($context)) {
            return null;
        }

        $entries = $context[$section] ?? null;

        if (! is_array($entries)) {
            return null;
        }

        $serialized = $entries[$key] ?? null;

        if (! is_string($serialized)) {
            return null;
        }

        $value = unserialize($serialized, ['allowed_classes' => false]);

        return is_scalar($value) ? $value : null;
    }
}
