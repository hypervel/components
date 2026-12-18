<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

class Decrement extends Counter
{
    private const string COMMAND_SCRIPT = "local command = 'DECRBY'\n" . self::SCRIPT;

    /**
     * Decrement the counter and replace its tag memberships.
     *
     * @param array<int, int|string> $tags
     */
    public function execute(string $key, int $value, array $tags): int|false
    {
        return $this->context->isCluster()
            ? $this->executeCluster($key, $value, $tags, 'decrBy')
            : $this->executeUsingLua($key, $value, $tags, $this->decrementWithTagsScript());
    }

    /**
     * Get the script for decrementing a tagged counter.
     */
    protected function decrementWithTagsScript(): string
    {
        return self::COMMAND_SCRIPT;
    }
}
