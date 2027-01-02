<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Bootstrap\LoadConfiguration;
use Symfony\Component\Finder\Finder;

use function array_keys;
use function basename;
use function file_exists;
use function Hypervel\Prompts\select;
use function is_null;
use function ksort;

final class ConfigPublishCommand extends Command
{
    protected ?string $signature = 'config:publish
                    {name? : The name of the configuration file to publish}
                    {--all : Publish all configuration files}
                    {--force : Overwrite any existing configuration files}';

    protected string $description = 'Publish configuration files to your application';

    public function handle(Filesystem $files): int
    {
        $publisher = new FilePublisher($files, $this->option('force'));
        $config = $this->getBaseConfigurationFiles();

        if (is_null($this->argument('name')) && $this->option('all')) {
            foreach ($config as $key => $file) {
                $this->publish($publisher, $key, $file);
            }

            return self::SUCCESS;
        }

        $name = (string) ($this->argument('name') ?? select(
            label: 'Which configuration file would you like to publish?',
            options: array_keys($config),
        ));

        if (! isset($config[$name])) {
            $this->components->error('Unrecognized configuration file.');

            return self::FAILURE;
        }

        $this->publish($publisher, $name, $config[$name]);

        return self::SUCCESS;
    }

    private function publish(FilePublisher $publisher, string $name, string $file): void
    {
        if ($publisher->publish($file, $this->hypervel->configPath($name . '.php'))) {
            $this->components->info("Published '{$name}' configuration file.");
        } else {
            $this->components->info("The '{$name}' configuration file already exists.");
        }
    }

    /** @return array<string, string> */
    private function getBaseConfigurationFiles(): array
    {
        $config = [];

        $shouldMergeConfiguration = $this->hypervel->shouldMergeFrameworkConfiguration();

        foreach (Finder::create()->files()->name('*.php')->in(LoadConfiguration::frameworkConfigPath()) as $file) {
            $path = $file->getPathname();
            $name = basename($path, '.php');

            $config[$name] = ($shouldMergeConfiguration && file_exists($stubPath = LoadConfiguration::frameworkConfigStubPath() . '/' . $name . '.php'))
                ? $stubPath
                : $path;
        }

        ksort($config);

        return $config;
    }
}
