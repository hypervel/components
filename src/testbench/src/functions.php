<?php

declare(strict_types=1);

namespace Hypervel\Testbench;

use Closure;
use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Foundation\Application;
use Hypervel\Routing\Router;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Composer;
use Hypervel\Support\ProcessUtils;
use Hypervel\Testbench\Contracts\Config as ConfigContract;
use Hypervel\Testbench\Contracts\TestCase as TestCaseContract;
use Hypervel\Testbench\Exceptions\ApplicationNotAvailableException;
use Hypervel\Testbench\Foundation\Config;
use Hypervel\Testbench\Foundation\Env;
use Hypervel\Testbench\Foundation\Process\ProcessDecorator;
use Hypervel\Testbench\Foundation\Process\RemoteCommand;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Testing\PendingCommand;
use InvalidArgumentException;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use PHPUnit\Runner\ShutdownHandler;
use PHPUnit\Runner\Version;
use ReflectionClass;
use UnexpectedValueException;

use function array_shift;
use function class_exists;
use function debug_backtrace;
use function defined;
use function dirname;
use function explode;
use function func_get_args;
use function func_num_args;
use function getcwd;
use function Hypervel\Filesystem\join_paths as filesystem_join_paths;
use function Hypervel\Support\php_binary as support_php_binary;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_dir;
use function is_file;
use function is_link;
use function is_null;
use function is_scalar;
use function is_string;
use function ltrim;
use function realpath;
use function rtrim;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use function version_compare;

/**
 * Register after resolving callback.
 *
 * Calls the callback when the given abstract is resolved, or immediately if already resolved.
 *
 * @api
 *
 * @template THypervel of ApplicationContract
 *
 * @param THypervel $app
 * @param null|(Closure(object, THypervel): mixed) $callback
 */
function after_resolving(ApplicationContract $app, string $name, ?Closure $callback = null): void
{
    $app->afterResolving($name, $callback);

    if ($app->resolved($name)) {
        value($callback, $app->make($name), $app);
    }
}

/**
 * Create Hypervel application instance.
 *
 * @api
 *
 * @param null|callable(ApplicationContract):void $resolvingCallback
 * @param array{
 *   extra?: array{
 *     env?: array,
 *     providers?: array<int, class-string>,
 *     dont-discover?: array<int, string>,
 *     bootstrappers?: null|array<int, class-string>|class-string
 *   },
 *   load_environment_variables?: bool,
 *   enables_package_discoveries?: bool
 * } $options
 */
function container(
    ?string $basePath = null,
    ?callable $resolvingCallback = null,
    array $options = [],
    ?Config $config = null
): Foundation\Application {
    if ($config instanceof Config) {
        return Foundation\Application::makeFromConfig($config, $resolvingCallback, $options);
    }

    return Foundation\Application::make($basePath, $resolvingCallback, $options);
}

/**
 * Run artisan command.
 *
 * @api
 *
 * @param array<string, mixed> $parameters
 */
function artisan(TestCaseContract|ApplicationContract $context, string $command, array $parameters = []): int
{
    if ($context instanceof ApplicationContract) {
        return $context->make(ConsoleKernel::class)->call($command, $parameters);
    }

    $pendingCommand = $context->artisan($command, $parameters);

    return $pendingCommand instanceof PendingCommand
        ? $pendingCommand->run()
        : $pendingCommand;
}

/**
 * Exit cleanly from a test process.
 *
 * Resets PHPUnit's shutdown handler message to prevent
 * "PHPUnit did not exit cleanly" warnings on process exit.
 */
function bail(?object $testCase, string|int $status = 0): never
{
    if ($testCase instanceof PHPUnitTestCase) {
        ShutdownHandler::resetMessage();
    }

    exit($status);
}

/**
 * Exit cleanly from a test process.
 */
function terminate(?object $testCase, string|int $status = 0): never
{
    bail($testCase, $status);
}

/**
 * Refresh the router's name and action lookup tables.
 *
 * Route names set via fluent ->name() after RouteCollection::add() are not
 * indexed until refreshNameLookups() runs. This function triggers that refresh.
 *
 * @api
 */
function refresh_router_lookups(Router $router): void
{
    $router->getRoutes()->refreshNameLookups();
}

/**
 * Load migration paths.
 *
 * Registers the given paths with the migrator so they're included when running migrations.
 *
 * @api
 *
 * @param array<int, string>|string $paths
 */
function load_migration_paths(ApplicationContract $app, array|string $paths): void
{
    after_resolving($app, 'migrator', static function (Migrator $migrator) use ($paths): void {
        foreach (Arr::wrap($paths) as $path) {
            $migrator->path($path);
        }
    });
}

/**
 * Get the path to the default skeleton application.
 *
 * Returns a path inside the active runtime skeleton, which Bootstrapper::bootstrap()
 * sets through the BASE_PATH constant.
 *
 * @api
 *
 * @no-named-arguments
 *
 * @param array<int, string>|string ...$path
 */
function default_skeleton_path(array|string $path = ''): string|false
{
    if (! defined('BASE_PATH')) {
        Bootstrapper::bootstrap();
    }

    $result = join_paths(BASE_PATH, ...Arr::wrap(func_num_args() > 1 ? func_get_args() : $path));

    return realpath($result);
}

/**
 * Determine if application is bootstrapped using Testbench's default skeleton.
 */
function uses_default_skeleton(?string $basePath = null): bool
{
    $basePath ??= base_path();

    return realpath(join_paths($basePath, 'bootstrap', '.testbench-default-skeleton')) !== false;
}

/**
 * Get the migration path by type.
 *
 * Returns the path to framework test migrations in the testbench package.
 * These are separate from the workbench app's migrations (which use database_path()).
 *
 * @api
 *
 * @throws InvalidArgumentException
 */
function default_migration_path(?string $type = null): string
{
    $basePath = dirname(__DIR__) . '/hypervel/migrations';

    $path = realpath(
        is_null($type)
            ? $basePath
            : join_paths($basePath, $type)
    );

    if ($path === false) {
        throw new InvalidArgumentException(
            sprintf('Unable to resolve migration path for type [%s]', $type ?? 'hypervel')
        );
    }

    return $path;
}

/**
 * Join the given paths together.
 */
function join_paths(?string $basePath, string ...$paths): string
{
    return filesystem_join_paths($basePath, ...$paths);
}

/**
 * Determine if the path is a symlink.
 *
 * @phpstan-impure
 */
function is_symlink(string $path): bool
{
    return is_link($path);
}

/**
 * Resolve filename from classname.
 *
 * @param class-string $className
 */
function filename_from_classname(string $className): string|false
{
    if (! class_exists($className, false)) {
        return false;
    }

    $classFileName = (new ReflectionClass($className))->getFileName();

    return $classFileName === false ? false : realpath($classFileName);
}

/**
 * Get the path to the testbench package folder.
 *
 * @no-named-arguments
 *
 * @param array<int, string>|string ...$path
 */
function testbench_path(array|string $path = ''): string
{
    $argumentCount = func_num_args();

    $workingPath = dirname(__DIR__);

    if ($argumentCount === 1 && is_string($path) && str_starts_with($path, './')) {
        return transform_relative_path($path, $workingPath) ?? $workingPath;
    }

    $paths = Arr::wrap($argumentCount > 1 ? func_get_args() : $path);
    $path = join_paths(array_shift($paths), ...$paths);

    return str_starts_with($path, './')
        ? transform_relative_path($path, $workingPath) ?? $workingPath
        : join_paths(rtrim($workingPath, DIRECTORY_SEPARATOR), $path);
}

/**
 * Get the path to the package root folder.
 *
 * @api
 *
 * @no-named-arguments
 *
 * @param array<int, string>|string ...$path
 */
function package_path(array|string $path = ''): string
{
    $argumentCount = func_num_args();

    $workingPath = once(static function (): string {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the test process sets the package working path in its environment)
        $configuredWorkingPath = Env::get('TESTBENCH_WORKING_PATH');

        $resolvedPath = realpath(match (true) {
            defined('TESTBENCH_WORKING_PATH') => TESTBENCH_WORKING_PATH,
            is_string($configuredWorkingPath) && $configuredWorkingPath !== '' => $configuredWorkingPath,
            default => Composer::rootPackage()['install_path'],
        });

        return $resolvedPath !== false ? $resolvedPath : getcwd();
    });

    if ($argumentCount === 1 && is_string($path) && str_starts_with($path, './')) {
        return transform_relative_path($path, $workingPath) ?? $workingPath;
    }

    $paths = Arr::wrap($argumentCount > 1 ? func_get_args() : $path);
    $path = join_paths(array_shift($paths), ...$paths);

    return str_starts_with($path, './')
        ? transform_relative_path($path, $workingPath) ?? $workingPath
        : join_paths(rtrim($workingPath, DIRECTORY_SEPARATOR), $path);
}

/**
 * Get defined environment variables to pass to subprocess.
 *
 * Filters out non-scalar values (arrays, objects) since environment
 * variables must be strings. This prevents "Array to string conversion"
 * errors when tests pollute $_SERVER with array values.
 *
 * @api
 *
 * @return array<string, null|bool|float|int|string>
 */
function defined_environment_variables(): array
{
    return (new Collection($_ENV + $_SERVER))
        ->keys()
        ->filter(static fn (mixed $key): bool => is_string($key))
        ->mapWithKeys(static fn (string $key): array => [$key => $_ENV[$key] ?? $_SERVER[$key] ?? null])
        ->filter(static fn (mixed $value): bool => $value === null || is_scalar($value))
        ->when(
            ! Env::has('TESTBENCH_WORKING_PATH'),
            static fn (Collection $env) => $env->put('TESTBENCH_WORKING_PATH', package_path())
        )->all();
}

/**
 * Get default environment variables.
 *
 * @api
 *
 * @param iterable<string, mixed> $variables
 * @return array<int, string>
 */
function parse_environment_variables(iterable $variables): array
{
    return (new Collection($variables))
        ->transform(static function (mixed $value, string $key): string {
            if (is_bool($value) || in_array($value, ['true', 'false'], true)) {
                // Unlike Orchestra's parenthesized values, these also work for raw environment consumers.
                $value = in_array($value, [true, 'true'], true) ? 'true' : 'false';
            } elseif ($value === null || $value === 'null') {
                $value = '(null)';
            } else {
                $value = (string) $value;
                $value = $key === 'APP_DEBUG'
                    ? sprintf('(%s)', trim($value, '()'))
                    : ($value === '' ? '(empty)' : quote_environment_value($value));
            }

            return "{$key}={$value}";
        })
        ->values()
        ->all();
}

/**
 * Quote a string for a dotenv entry.
 */
function quote_environment_value(string $value): string
{
    return '"' . str_replace(
        ['\\', '"', '$', "\n", "\r", "\f", "\t", "\v"],
        ['\\\\', '\"', '\$', '\n', '\r', '\f', '\t', '\v'],
        $value,
    ) . '"';
}

/**
 * Determine if the Hypervel application's vendor directory already matches the working vendor path.
 *
 * @api
 */
function hypervel_vendor_exists(ApplicationContract $app, ?string $workingPath = null): bool
{
    $filesystem = new \Hypervel\Filesystem\Filesystem;

    $appVendorPath = $app->basePath('vendor');
    $workingPath ??= Composer::vendorPath(package_path());

    return $filesystem->isFile(join_paths($appVendorPath, 'autoload.php'))
        && $filesystem->hash(join_paths($appVendorPath, 'autoload.php')) === $filesystem->hash(join_paths($workingPath, 'autoload.php'));
}

/**
 * Transform realpath to alias path.
 *
 * @api
 */
function transform_realpath_to_relative(string $path, ?string $workingPath = null, string $prefix = ''): string
{
    $separator = DIRECTORY_SEPARATOR;

    if ($workingPath !== null) {
        return str_replace(rtrim($workingPath, $separator) . $separator, $prefix . $separator, $path);
    }

    $hypervelPath = default_skeleton_path();
    $workbenchPath = workbench_path();
    $packagePath = package_path();

    return match (true) {
        $hypervelPath !== false && str_starts_with($path, $hypervelPath) => str_replace($hypervelPath . $separator, '@hypervel' . $separator, $path),
        str_starts_with($path, $workbenchPath) => str_replace($workbenchPath . $separator, '@workbench' . $separator, $path),
        str_starts_with($path, $packagePath) => str_replace($packagePath . $separator, '.' . $separator, $path),
        $prefix !== '' => implode($separator, [$prefix, ltrim($path, $separator)]),
        default => $path,
    };
}

/**
 * Transform relative path to an absolute path using the given working path.
 */
function transform_relative_path(?string $path, string $workingPath): ?string
{
    if ($path === null || $path === '') {
        return $path;
    }

    if ($path === '@testbench') {
        return default_skeleton_path() ?: $path;
    }

    if (str_starts_with($path, './') || str_starts_with($path, '../')) {
        return realpath(join_paths($workingPath, $path)) ?: join_paths($workingPath, $path);
    }

    return $path;
}

/**
 * Get the workbench configuration.
 *
 * @api
 *
 * @return array<string, mixed>
 */
function workbench(): array
{
    /** @var ConfigContract $config */
    $config = app()->bound(ConfigContract::class)
        ? app()->make(ConfigContract::class)
        : new Config;

    return $config->getWorkbenchAttributes();
}

/**
 * Get the path to the workbench folder.
 *
 * @api
 *
 * @no-named-arguments
 *
 * @param array<int, string>|string ...$path
 */
function workbench_path(array|string $path = ''): string
{
    $argumentCount = func_num_args();

    $packageWorkbenchPath = package_path('workbench');
    $workingPath = is_dir($packageWorkbenchPath)
        || is_file(package_path('testbench.yaml'))
        || is_file(package_path('testbench.yaml.example'))
        || is_file(package_path('testbench.yaml.dist'))
            ? $packageWorkbenchPath
            : testbench_path('workbench');

    if ($argumentCount === 1 && is_string($path) && str_starts_with($path, './')) {
        return transform_relative_path($path, $workingPath) ?? $workingPath;
    }

    $paths = Arr::wrap($argumentCount > 1 ? func_get_args() : $path);
    $path = join_paths(array_shift($paths), ...$paths);

    return str_starts_with($path, './')
        ? transform_relative_path($path, $workingPath) ?? $workingPath
        : join_paths(rtrim($workingPath, DIRECTORY_SEPARATOR), $path);
}

/**
 * Get the package-relative path to the testbench folder.
 *
 * @no-named-arguments
 *
 * @param array<int, string>|string ...$path
 */
function testbench_relative_path(array|string $path = ''): string
{
    $resolvedPath = testbench_path(...Arr::wrap(func_num_args() > 1 ? func_get_args() : $path));
    $packageRoot = rtrim(package_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    return str_starts_with($resolvedPath, $packageRoot)
        ? substr($resolvedPath, strlen($packageRoot))
        : $resolvedPath;
}

/**
 * Get the package-relative path to the workbench folder.
 *
 * @no-named-arguments
 *
 * @param array<int, string>|string ...$path
 */
function workbench_relative_path(array|string $path = ''): string
{
    $resolvedPath = workbench_path(...Arr::wrap(func_num_args() > 1 ? func_get_args() : $path));
    $packageRoot = rtrim(package_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    return str_starts_with($resolvedPath, $packageRoot)
        ? substr($resolvedPath, strlen($packageRoot))
        : $resolvedPath;
}

/**
 * Compare the installed version of a package.
 *
 * Replaced and provided packages only have version ranges, so comparing them
 * returns whether those ranges satisfy the comparison, using equality when no
 * operator is given.
 *
 * @api
 *
 * @template TOperator of null|string
 *
 * @param TOperator $operator
 * @return (TOperator is null ? bool|int : bool)
 *
 * @throws OutOfBoundsException
 * @throws UnexpectedValueException
 */
function package_version_compare(string $package, string $version, ?string $operator = null): int|bool
{
    $versionParser = new VersionParser;
    $prettyVersion = InstalledVersions::getPrettyVersion($package);

    if ($prettyVersion === null) {
        // Composer constraints do not accept the word operators that version_compare() allows.
        $operator = match ($operator) {
            'lt' => '<',
            'le' => '<=',
            'gt' => '>',
            'ge' => '>=',
            'eq' => '==',
            'ne' => '!=',
            default => $operator,
        };

        return InstalledVersions::satisfies($versionParser, $package, ($operator ?? '=') . $version);
    }

    $normalizedPackageVersion = $versionParser->normalize($prettyVersion);
    $normalizedVersion = $versionParser->normalize($version);

    if ($operator === null) {
        return version_compare($normalizedPackageVersion, $normalizedVersion);
    }

    return version_compare($normalizedPackageVersion, $normalizedVersion, $operator);
}

/**
 * Compare the installed Hypervel framework version.
 *
 * @api
 *
 * @template TOperator of null|string
 *
 * @param TOperator $operator
 * @return (TOperator is null ? int : bool)
 *
 * @throws UnexpectedValueException
 */
function hypervel_version_compare(string $version, ?string $operator = null): int|bool
{
    $versionParser = new VersionParser;
    $normalizedApplicationVersion = $versionParser->normalize(Application::VERSION);
    $normalizedVersion = $versionParser->normalize($version);

    if ($operator === null) {
        return version_compare($normalizedApplicationVersion, $normalizedVersion);
    }

    return version_compare($normalizedApplicationVersion, $normalizedVersion, $operator);
}

/**
 * Compare the running PHP version.
 *
 * @api
 *
 * @template TOperator of null|string
 *
 * @param TOperator $operator
 * @return (TOperator is null ? int : bool)
 *
 * @throws UnexpectedValueException
 */
function php_version_compare(string $version, ?string $operator = null): int|bool
{
    $versionParser = new VersionParser;
    // PHP 8.6 development and pre-release builds compare as 8.6.0.
    $normalizedPhpVersion = $versionParser->normalize(PHP_VERSION_ID === 80600 ? '8.6.0' : PHP_VERSION);
    $normalizedVersion = $versionParser->normalize($version);

    if ($operator === null) {
        return version_compare($normalizedPhpVersion, $normalizedVersion);
    }

    return version_compare($normalizedPhpVersion, $normalizedVersion, $operator);
}

/**
 * Compare the installed PHPUnit version.
 *
 * Development builds compare as their release version.
 *
 * @api
 *
 * @template TOperator of null|string
 *
 * @param TOperator $operator
 * @return (TOperator is null ? int : bool)
 *
 * @throws UnexpectedValueException
 */
function phpunit_version_compare(string $version, ?string $operator = null): int|bool
{
    $versionParser = new VersionParser;
    $normalizedPhpunitVersion = $versionParser->normalize(explode('-', Version::id(), 2)[0]);
    $normalizedVersion = $versionParser->normalize($version);

    if ($operator === null) {
        return version_compare($normalizedPhpunitVersion, $normalizedVersion);
    }

    return version_compare($normalizedPhpunitVersion, $normalizedVersion, $operator);
}

/**
 * Ensure the provided application is available or throw an exception.
 *
 * @internal
 *
 * @throws ApplicationNotAvailableException
 */
function hypervel_or_fail(?ApplicationContract $app, ?string $caller = null): Application
{
    if ($app instanceof Application) {
        return $app;
    }

    if ($caller === null) {
        $debug = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? null;

        if (is_array($debug) && isset($debug['class'])) {
            $caller = sprintf('%s::%s', $debug['class'], $debug['function']);
        } elseif (is_array($debug)) {
            $caller = $debug['function'];
        }
    }

    throw ApplicationNotAvailableException::make($caller);
}

/**
 * Determine if current test is handled via parallel testing.
 *
 * @api
 */
function in_parallel_testing(): bool
{
    $container = Container::getInstance();

    // Without an application, such as in a data provider, there is no token resolver to honor.
    $parallelTesting = $container instanceof ApplicationContract
        ? $container->make(ParallelTesting::class)
        : new ParallelTesting($container);

    return $parallelTesting->inParallel();
}

/**
 * Determine if running via the Testbench CLI.
 */
function is_testbench_cli(?bool $dusk = null): bool
{
    $usingTestbench = defined('TESTBENCH_CORE');
    $usingTestbenchDusk = defined('TESTBENCH_DUSK');

    return match ($dusk) {
        false => $usingTestbench === true && $usingTestbenchDusk === false,
        true => $usingTestbench === true && $usingTestbenchDusk === true,
        default => $usingTestbench === true,
    };
}

/**
 * Determine the PHP binary.
 *
 * @api
 */
function php_binary(bool $escape = false): string
{
    $phpBinary = support_php_binary();

    return $escape ? ProcessUtils::escapeArgument($phpBinary) : $phpBinary;
}

/**
 * Run remote action using Testbench CLI.
 *
 * Spawns a subprocess to run a console command, useful for testing scenarios
 * that require process isolation (e.g., queue workers with job timeouts).
 *
 * @api
 *
 * @param array<int, string>|Closure|string $command The command to run
 * @param array<string, mixed>|string $env Environment variables or APP_ENV value
 * @param null|bool $tty Whether to enable TTY mode
 */
function remote(Closure|array|string $command, array|string $env = [], ?bool $tty = null): ProcessDecorator
{
    if (is_string($env)) {
        $env = ['APP_ENV' => $env];
    }

    // Run this Testbench's own binary with the package's autoloader. That works for any
    // Composer vendor or bin directory, and for path-repository installs where the
    // binary's own location resolves to the source checkout.
    $env['HYPERVEL_AUTOLOAD_PATH'] ??= Composer::vendorPath(package_path()) . '/autoload.php';

    $remote = new RemoteCommand(package_path(), $env, $tty);

    return $remote->handle(testbench_path('bin/testbench'), $command);
}
