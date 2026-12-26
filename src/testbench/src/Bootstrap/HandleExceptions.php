<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Bootstrap;

use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Log\LogManager;
use Hypervel\Testbench\Exceptions\DeprecatedException;
use Hypervel\Testbench\Foundation\Env;
use Override;

use function array_merge;
use function class_exists;
use function Hypervel\Filesystem\join_paths;

/**
 * @internal
 */
final class HandleExceptions extends \Hypervel\Foundation\Bootstrap\HandleExceptions
{
    /**
     * Report a deprecation to the "deprecations" logger.
     *
     * @throws DeprecatedException
     */
    #[Override]
    public function handleDeprecationError(string $message, string $file, int $line, int $level = E_DEPRECATED): void
    {
        rescue(function () use ($message, $file, $line, $level): void {
            parent::handleDeprecationError($message, $file, $line, $level);
        }, report: false);

        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the test runner sets this for the test process)
        $testbenchConvertDeprecationsToExceptions = (bool) Env::get(
            'TESTBENCH_CONVERT_DEPRECATIONS_TO_EXCEPTIONS',
            false
        );

        if ($testbenchConvertDeprecationsToExceptions === true) {
            throw new DeprecatedException($message, $level, $file, $line);
        }
    }

    /**
     * Ensure the "deprecations" logger is configured.
     */
    #[Override]
    protected function ensureDeprecationLoggerIsConfigured(ConfigRepository $config): void
    {
        // @phpstan-ignore hypervel.untypedConfigRead (Deprecation handling must inspect partially configured log channels.)
        if ($config->get('logging.channels.deprecations')) {
            return;
        }

        $options = $config->array('logging.deprecations');

        $driver = $options['channel'] ?? 'null';
        // Full traces identify the deprecation call site during tests.
        $trace = $config->boolean('logging.deprecations.trace', true);

        if ($driver === 'single') {
            $config->set('logging.channels.deprecations', array_merge($config->array('logging.channels.single'), [
                // @phpstan-ignore method.nonObject (deprecations are logged after `bootstrap()` sets the application)
                'path' => self::$app->storagePath(join_paths('logs', 'deprecations.log')),
            ]));
        } else {
            $config->set('logging.channels.deprecations', $config->array("logging.channels.{$driver}"));
        }

        $config->set('logging.deprecations', [
            'channel' => 'deprecations',
            'trace' => $trace,
        ]);
    }

    /**
     * Determine if deprecation errors should be ignored.
     */
    #[Override]
    protected function shouldIgnoreDeprecationErrors(): bool
    {
        return ! class_exists(LogManager::class)
            || self::$app === null
            || ! self::$app->hasBeenBootstrapped()
            // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the test runner sets this for the test process)
            || ! (bool) Env::get('LOG_DEPRECATIONS_WHILE_TESTING', true);
    }
}
