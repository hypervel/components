<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use RuntimeException;

use function intval;

class LangPublishCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'lang:publish
                    {--existing : Publish and overwrite only the files that have already been published}
                    {--force : Overwrite any existing files}';

    /**
     * The console command description.
     */
    protected string $description = 'Publish all language files that are available for customization';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $files = $this->hypervel->make(Filesystem::class);
        $langPath = $this->hypervel->langPath('en');
        $files->ensureDirectoryExists($langPath);

        foreach ($files->files(__DIR__ . '/../../../translation/lang/en') as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $to = $langPath . '/' . $file->getFilename();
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

                $files->replace($to, $files->get($file->getPathname()), $mode);
            }
        }

        $this->components->info('Language files published successfully.');
    }
}
