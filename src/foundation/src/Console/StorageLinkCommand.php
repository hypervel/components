<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use RuntimeException;

use function dirname;
use function file_exists;
use function Hypervel\Filesystem\realpath_allow_missing;
use function is_link;
use function readlink;
use function str_starts_with;

class StorageLinkCommand extends Command
{
    protected ?string $signature = 'storage:link
                {--relative : Create the symbolic link using relative paths}
                {--force : Recreate existing symbolic links}';

    protected string $description = 'Create the symbolic links configured for the application';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $relative = $this->option('relative');
        $force = (bool) $this->option('force');
        $files = $this->hypervel->make('files');

        $status = self::SUCCESS;

        foreach ($this->links() as $link => $target) {
            $isLink = is_link($link);
            if ($isLink && $force) {
                if (! $files->delete($link) && (file_exists($link) || is_link($link))) {
                    throw new RuntimeException("Unable to delete the existing link [{$link}].");
                }
            } elseif ($isLink || file_exists($link)) {
                if ($this->linksTo($link, $target)) {
                    $this->components->info("The [{$link}] link already exists.");
                } else {
                    $this->components->error("The path [{$link}] already exists and does not link to [{$target}].");
                    $status = self::FAILURE;
                }

                continue;
            }

            if ($relative) {
                $files->relativeLink($target, $link);
            } elseif ($files->link($target, $link) === false) {
                throw new RuntimeException("Unable to create a link from [{$link}] to [{$target}].");
            }

            if (! $this->linksTo($link, $target)) {
                throw new RuntimeException("Unable to create a link from [{$link}] to [{$target}].");
            }

            $this->components->info("The [{$link}] link has been connected to [{$target}].");
        }

        return $status;
    }

    /**
     * Get the symbolic links that are configured for the application.
     *
     * @return array<string, string>
     */
    protected function links(): array
    {
        return $this->hypervel->make('config')->array('filesystems.links');
    }

    private function linksTo(string $link, string $target): bool
    {
        if (! is_link($link)) {
            return false;
        }

        $destination = readlink($link);
        if ($destination === false) {
            return false;
        }

        // Storage may be mounted after deployment.
        $path = str_starts_with($destination, '/') ? $destination : dirname($link) . '/' . $destination;

        return realpath_allow_missing($path) === realpath_allow_missing($target);
    }
}
