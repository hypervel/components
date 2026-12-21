<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use InvalidArgumentException;

use function array_all;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

final readonly class TenantArchiveDatasetChunk
{
    /**
     * Describe one chunk and the position immediately after it.
     *
     * @param array<string, mixed> $cursor
     * @param array<string, mixed> $metadata
     * @param null|iterable<string> $contents
     */
    private function __construct(
        public array $cursor,
        public array $metadata,
        public ?TenantArchiveFile $file,
        public ?iterable $contents,
    ) {
        if ($cursor === [] || ! self::isMap($cursor) || ! self::isMap($metadata)) {
            throw new InvalidArgumentException('Provide a nonempty dataset cursor and metadata that round-trip as JSON maps.');
        }
    }

    /**
     * Capture a file from its source disk.
     *
     * @param array<string, mixed> $cursor
     * @param array<string, mixed> $metadata
     */
    public static function file(array $cursor, array $metadata, TenantArchiveFile $file): self
    {
        return new self($cursor, $metadata, $file, null);
    }

    /**
     * Generate bytes lazily. Throw before the iterable ends if the source is incomplete.
     *
     * @param array<string, mixed> $cursor
     * @param array<string, mixed> $metadata
     * @param iterable<string> $contents
     */
    public static function stream(array $cursor, array $metadata, iterable $contents): self
    {
        return new self($cursor, $metadata, null, $contents);
    }

    /**
     * Check that serialization preserves the participant's keys and values.
     *
     * @internal
     */
    public static function isMap(mixed $value): bool
    {
        if (! is_array($value) || ! array_all($value, static fn (mixed $_value, int|string $key): bool => is_string($key))) {
            return false;
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES);

        return $json !== false && json_decode($json, true) === $value;
    }
}
