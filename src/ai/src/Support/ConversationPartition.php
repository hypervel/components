<?php

declare(strict_types=1);

namespace Hypervel\Ai\Support;

use Hypervel\Ai\AiManager;
use Hypervel\Container\Container;

use function is_int;
use function is_string;

readonly class ConversationPartition
{
    /**
     * Create a resolved conversation partition.
     */
    public function __construct(
        public string $column,
        public int|string $value,
    ) {
    }

    /**
     * Resolve the configured column and the current operation's partition together.
     */
    public static function current(?string $writeTarget = null): ?self
    {
        $manager = Container::getInstance()->make(AiManager::class);
        $column = $manager->conversationPartitionColumn();

        if ($column === null) {
            return null;
        }

        $value = $manager->conversationPartition();

        if ($writeTarget !== null) {
            $manager->ensureConversationWriteAllowed($writeTarget);
        }

        // @phpstan-ignore argument.type (a partition column is set together with its resolver)
        return new self($column, $value);
    }

    /**
     * Determine whether a value represents this partition.
     */
    public function matches(mixed $value): bool
    {
        return (is_int($value) || is_string($value))
            && (string) $value === (string) $this->value;
    }
}
