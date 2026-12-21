<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

class Increment extends Counter
{
    private const string COMMAND_SCRIPT = "local command = 'INCRBY'\n" . self::SCRIPT;

    /**
     * Increment the counter and replace its tag memberships.
     *
     * @param array<int, int|string> $tags
     */
    public function execute(string $key, int $value, array $tags): int|false
    {
        return $this->context->isCluster()
            ? $this->executeCluster($key, $value, $tags, 'incrBy')
            : $this->executeUsingLua($key, $value, $tags, $this->incrementWithTagsScript());
    }

    /**
     * Get the script for incrementing a tagged counter.
     */
    protected function incrementWithTagsScript(): string
    {
        return self::COMMAND_SCRIPT;
    }
}
