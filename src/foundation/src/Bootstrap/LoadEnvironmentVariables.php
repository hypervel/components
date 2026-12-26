<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Bootstrap;

use Dotenv\Exception\InvalidFileException;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\DotenvManager;
use Hypervel\Support\Env;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

use function is_file;

class LoadEnvironmentVariables
{
    /**
     * Bootstrap the given application.
     */
    public function bootstrap(Application $app): void
    {
        $this->checkForSpecificEnvironmentFile($app);

        if ($app->configurationIsCached()) {
            return;
        }

        try {
            DotenvManager::safeLoad(
                // @phpstan-ignore argument.type (an application that loads its environment has a base path)
                [$app->environmentPath()],
                $app->environmentFile()
            );
        } catch (InvalidFileException $e) {
            $this->writeErrorAndDie($e);
        }
    }

    /**
     * Detect if a custom environment file matching the APP_ENV exists.
     */
    protected function checkForSpecificEnvironmentFile(Application $app): void
    {
        // Match Application::detectEnvironment(), including HTTP-mode server bootstrap.
        if (($input = new ArgvInput)->hasParameterOption('--env')
            && $this->setEnvironmentFilePath($app, $app->environmentFile() . '.' . $input->getParameterOption('--env'))) {
            return;
        }

        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (selects the environment file before it loads)
        $environment = Env::get('APP_ENV');

        if (! $environment) {
            return;
        }

        $this->setEnvironmentFilePath(
            $app,
            $app->environmentFile() . '.' . $environment
        );
    }

    /**
     * Load a custom environment file.
     */
    protected function setEnvironmentFilePath(Application $app, string $file): bool
    {
        if (is_file($app->environmentPath() . '/' . $file)) {
            $app->loadEnvironmentFrom($file);

            return true;
        }

        return false;
    }

    /**
     * Write the error information to the screen and exit.
     */
    protected function writeErrorAndDie(InvalidFileException $e): never
    {
        $output = (new ConsoleOutput)->getErrorOutput();

        $output->writeln('The environment file is invalid!');
        $output->writeln($e->getMessage());

        // Laravel also sets an HTTP 500 status for FPM. Hypervel bootstraps from the CLI before any response exists.
        exit(1);
    }
}
