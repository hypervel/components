<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Console\GeneratorPaths;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\ProviderRegistrations;

use function count;
use function realpath;
use function sprintf;

final class StubPublishCommand extends Command
{
    protected ?string $signature = 'stub:publish
                    {--existing : Publish and overwrite only the files that have already been published}
                    {--force : Overwrite any existing files}';

    protected string $description = 'Publish all stubs that are available for customization';

    public function handle(GeneratorPaths $paths, Filesystem $files, ProviderRegistrations $registrations): void
    {
        $publisher = new FilePublisher($files, $this->option('force'), $this->option('existing'));
        $stubs = [];
        foreach ($registrations->stubDirectories as $directory) {
            foreach ($files->files($directory) as $stub) {
                if ($stub->getExtension() !== 'stub') {
                    continue;
                }

                $name = $stub->getFilename();
                $path = $stub->getPathname();
                if (isset($stubs[$name]) && realpath($stubs[$name]) !== $stub->getRealPath()) {
                    $this->fail("Conflicting stub sources [{$stubs[$name]}] and [{$path}]. Give each stub a unique filename.");
                }

                $stubs[$name] = $path;
            }
        }

        $published = 0;
        foreach ($stubs as $name => $from) {
            if ($publisher->publish($from, $paths->root . '/stubs/' . $name)) {
                ++$published;
            }
        }

        $this->components->info(sprintf('Stubs published: %d, skipped: %d.', $published, count($stubs) - $published));
    }
}
