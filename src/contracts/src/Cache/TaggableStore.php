<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

/**
 * For put and putMany, null stores permanently. Nonpositive seconds on
 * put, putMany or touch delete the affected keys.
 */
interface TaggableStore extends Store
{
    public function supportsTags(): bool;

    /** @param non-empty-list<non-empty-string> $tags */
    public function invalidateTags(array $tags): bool;

    /** @param null|non-empty-list<non-empty-string> $tags */
    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool;

    /**
     * @param array<array-key, mixed> $values
     * @param null|non-empty-list<non-empty-string> $tags
     */
    public function putMany(array $values, ?int $seconds, ?array $tags = null): bool;

    /**
     * @param null|positive-int $seconds
     * @param null|non-empty-list<non-empty-string> $tags
     */
    public function add(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool;

    /**
     * Preserve existing tags unless replacements are supplied.
     *
     * @param null|non-empty-list<non-empty-string> $tags
     */
    public function increment(string $key, int $value = 1, ?array $tags = null): int|false;
}
