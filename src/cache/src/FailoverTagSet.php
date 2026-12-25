<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Contracts\Cache\Store;

/**
 * Tag set for the failover store.
 *
 * A flush forgets each tag's identifier on every backing store, so tagged entries
 * a lower-priority store still holds cannot come back after a later failover.
 */
class FailoverTagSet extends VersionedTagSet
{
    /**
     * The cache store implementation.
     *
     * @var FailoverStore
     */
    protected Store $store;

    /**
     * Create a new FailoverTagSet instance.
     *
     * @param array<int, string> $names
     */
    public function __construct(FailoverStore $store, array $names = [])
    {
        parent::__construct($store, $names);
    }

    /**
     * Reset all tags in the set.
     */
    public function reset(): bool
    {
        return $this->flush();
    }

    /**
     * Flush all the tags in the set.
     */
    public function flush(): bool
    {
        // The next read creates a new identifier on whichever store serves it.
        return $this->attemptEach(
            $this->names,
            fn (string $name): bool => $this->store->forget($this->tagKey($name)),
        );
    }
}
