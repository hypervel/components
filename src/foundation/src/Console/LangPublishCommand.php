<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Translation\TranslationServiceProvider;

final class LangPublishCommand extends Command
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

    public function handle(Filesystem $files): void
    {
        $publisher = new FilePublisher($files, $this->option('force'), $this->option('existing'));
        $published = $skipped = 0;

        foreach ($files->files(TranslationServiceProvider::frameworkLangPath() . '/en') as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            if ($publisher->publish($file->getPathname(), $this->hypervel->langPath('en/' . $file->getFilename()))) {
                ++$published;
            } else {
                ++$skipped;
            }
        }

        $this->components->info("Language files published: {$published}, skipped: {$skipped}.");
    }
}
