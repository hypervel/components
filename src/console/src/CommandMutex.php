<?php

declare(strict_types=1);

namespace Hypervel\Console;

use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Support\InteractsWithTime;
use InvalidArgumentException;

use function method_exists;

final readonly class CommandMutex
{
    use InteractsWithTime;

    public function __construct(private CacheManager $cache)
    {
    }

    public function acquire(Command $command): ?Lock
    {
        $seconds = method_exists($command, 'isolationLockExpiresAt')
            ? $this->expirySeconds($command->isolationLockExpiresAt())
            : 3600;

        if ($seconds < 1) {
            throw new InvalidArgumentException('The command isolation lock lifetime must be positive.');
        }

        $lock = $this->lock($command, $seconds);

        return $lock->acquire() ? $lock : null;
    }

    public function exists(Command $command): bool
    {
        return $this->lock($command)->isLocked();
    }

    public function forceRelease(Command $command): void
    {
        $this->lock($command)->forceRelease();
    }

    private function lock(Command $command, int $seconds = 0): Lock
    {
        return $this->cache->coordinationStore()->lock($this->commandMutexName($command), $seconds);
    }

    /**
     * Get the isolatable command mutex name.
     */
    private function commandMutexName(Command $command): string
    {
        $baseName = 'framework' . DIRECTORY_SEPARATOR . 'command-' . $command->getName();

        return method_exists($command, 'isolatableId')
            ? $baseName . '-' . $command->isolatableId()
            : $baseName;
    }
}
