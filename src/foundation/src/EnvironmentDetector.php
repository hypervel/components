<?php

declare(strict_types=1);

namespace Hypervel\Foundation;

use Closure;
use Hypervel\Console\ManuallyFailedException;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Support\DotenvManager;
use InvalidArgumentException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;

use function str_starts_with;
use function substr;
use function trim;

class EnvironmentDetector
{
    /**
     * Detect the application's current environment.
     *
     * @param Closure(): string $callback
     * @param null|array<int, string> $consoleArgs
     */
    public function detect(Closure $callback, ?array $consoleArgs = null): string
    {
        return self::getEnvironmentArgument($consoleArgs ?? []) ?? $callback();
    }

    /**
     * Reload the environment without changing the project or its writable runtime.
     *
     * @internal
     * @return array<string, false|string>
     */
    public static function freshCommandEnvironment(ApplicationContract $app): array
    {
        return [
            'HYPERVEL_AUTOLOAD_PATH' => $app->make(PackageManifest::class)->vendorPath . '/autoload.php',
            'HYPERVEL_PACKAGE_RUNTIME' => $app->basePath(),
        ] + DotenvManager::freshProcessEnvironment();
    }

    /** @internal */
    public static function startupEnvironmentOption(): ?string
    {
        return self::getEnvironmentArgument((new ArgvInput)->getRawTokens());
    }

    /**
     * A cache or repair uses the booted application's paths. Switching only
     * the child process would publish another environment's configuration there.
     *
     * @internal
     */
    public static function ensureStartupEnvironment(InputInterface $input): ?string
    {
        $environment = self::startupEnvironmentOption();

        if ($input->hasParameterOption('--env', true) && ($environment === null || $input->getOption('env') !== $environment)) {
            throw new ManuallyFailedException('The environment is selected at startup. Run Artisan with --env in a separate process.');
        }

        return $environment;
    }

    /**
     * @param array<int, string> $args
     */
    private static function getEnvironmentArgument(array $args): ?string
    {
        $environment = null;

        foreach ($args as $index => $argument) {
            if ($argument === '--') {
                break;
            }

            if ($argument === '--env') {
                $environment = $args[$index + 1] ?? '';
            } elseif (str_starts_with($argument, '--env=')) {
                $environment = substr($argument, 6);
            } else {
                continue;
            }

            if (trim($environment) === '' || str_starts_with($environment, '-')) {
                throw new InvalidArgumentException('The --env option requires an environment name.');
            }
        }

        return $environment;
    }
}
