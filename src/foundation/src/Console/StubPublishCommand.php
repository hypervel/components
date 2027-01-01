<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Console\GeneratorPaths;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Events\PublishingStubs;
use RuntimeException;

use function intval;
use function ltrim;

class StubPublishCommand extends Command
{
    protected ?string $signature = 'stub:publish
                    {--existing : Publish and overwrite only the files that have already been published}
                    {--force : Overwrite any existing files}';

    protected string $description = 'Publish all stubs that are available for customization';

    public function handle(GeneratorPaths $paths, Filesystem $files, Dispatcher $events): void
    {
        $stubsPath = $paths->root . '/stubs';
        $files->ensureDirectoryExists($stubsPath);

        $event = new PublishingStubs;
        $event->addDirectory(__DIR__ . '/stubs');
        $event->addDirectory(__DIR__ . '/../../../database/src/Console/Factories/stubs');
        $event->addDirectory(__DIR__ . '/../../../database/src/Console/Seeds/stubs');
        $event->addDirectory(__DIR__ . '/../../../database/src/Migrations/stubs');
        $event->addDirectory(__DIR__ . '/../../../routing/src/Console/stubs');

        if ($events->hasListeners(PublishingStubs::class)) {
            $events->dispatch($event);
        }

        foreach ($event->stubs as $from => $to) {
            $to = $stubsPath . DIRECTORY_SEPARATOR . ltrim($to, DIRECTORY_SEPARATOR);
            $exists = $files->exists($to);

            if ((! $this->option('existing') && (! $exists || $this->option('force')))
                || ($this->option('existing') && $exists)) {
                $mode = null;

                if ($exists) {
                    $permissions = $files->chmod($to);

                    if ($permissions === false) {
                        throw new RuntimeException("Unable to determine permissions for [{$to}].");
                    }

                    $mode = intval($permissions, 8);
                }

                $files->replace($to, $files->get($from), $mode);
            }
        }

        $this->components->info('Stubs published successfully.');
    }
}
