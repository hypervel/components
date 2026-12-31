<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Bootstrap;

use Dotenv\Exception\InvalidFileException;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\EnvironmentDetector;
use Hypervel\Support\DotenvManager;
use Hypervel\Support\Env;
use RuntimeException;

use function is_file;
use function is_string;
use function trim;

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
        } catch (InvalidFileException) {
            // Dotenv's message includes the offending value.
            throw new RuntimeException("Invalid environment file [{$app->environmentFilePath()}]. Check the Dotenv syntax.");
        }
    }

    protected function checkForSpecificEnvironmentFile(Application $app): void
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (selects the environment file before it loads)
        $environment = EnvironmentDetector::startupEnvironmentOption() ?? Env::get('APP_ENV');

        if (! is_string($environment) || trim($environment) === '') {
            return;
        }

        $file = $app->environmentFile() . '.' . $environment;

        if (is_file($app->environmentPath() . '/' . $file)) {
            $app->loadEnvironmentFrom($file);
        }
    }
}
