<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Filesystem\Filesystem;
use RuntimeException;

use function dirname;
use function intval;

/** @internal */
final readonly class FilePublisher
{
    public function __construct(
        private Filesystem $files,
        private bool $force,
        private bool $existing = false,
    ) {
    }

    public function publish(string $from, string $to): bool
    {
        $exists = $this->files->exists($to);
        if ($this->existing ? ! $exists : $exists && ! $this->force) {
            return false;
        }

        $mode = null;
        if ($exists) {
            $permissions = $this->files->chmod($to);

            if ($permissions === false) {
                throw new RuntimeException("Unable to determine permissions for [{$to}].");
            }

            $mode = intval($permissions, 8);
        } else {
            $this->files->ensureDirectoryExists(dirname($to));
        }

        $this->files->replaceUsing($to, function (string $temporary) use ($from, $to): void {
            if (! $this->files->copy($from, $temporary)) {
                throw new RuntimeException("Unable to copy [{$from}] to [{$to}].");
            }
        }, $mode);

        return true;
    }
}
