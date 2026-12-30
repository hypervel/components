<?php

declare(strict_types=1);

namespace Hypervel\Testbench;

use FilesystemIterator;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Composer;
use Hypervel\Testbench\Contracts\Config as ConfigContract;
use Hypervel\Testbench\Foundation\Config;
use Hypervel\Testbench\Foundation\Env;
use Hypervel\Testbench\Foundation\EnvironmentFile;
use Hypervel\Testing\ParallelTesting;
use JsonException;
use RuntimeException;
use SplFileInfo;
use Throwable;

use function array_pop;
use function array_reverse;
use function count;
use function ctype_digit;
use function define;
use function defined;
use function exec;
use function file_exists;
use function glob;
use function hash_equals;
use function Hypervel\Filesystem\glob_quote;
use function implode;
use function is_array;
use function is_dir;
use function is_int;
use function is_readable;
use function is_string;
use function json_decode;
use function json_encode;
use function posix_getpid;
use function posix_getppid;
use function posix_getuid;
use function preg_match;
use function preg_split;
use function putenv;
use function realpath;
use function register_shutdown_function;
use function str_starts_with;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function trim;

class Bootstrapper
{
    protected const string RUNTIME_PROCESS_MARKER = '.testbench-process';

    protected static ?ConfigContract $configuration = null;

    protected static ?Filesystem $filesystem = null;

    /**
     * The path to the disposable runtime copy of the workbench.
     *
     * Null until bootstrap() creates the copy.
     */
    protected static ?string $runtimePath = null;

    /**
     * The skeleton directory the runtime copy was made from.
     */
    protected static ?string $runtimeSourcePath = null;

    /**
     * The working package's vendor directory, which the runtime copy links when its skeleton has none.
     */
    protected static ?string $runtimeVendorPath = null;

    /**
     * Bootstrap the testbench environment.
     *
     * @param null|string $configurationPath the directory to load testbench.yaml from, instead of resolveConfigurationPath()
     */
    public static function bootstrap(?string $configurationPath = null): void
    {
        $workingPath = defined('TESTBENCH_WORKING_PATH') ? TESTBENCH_WORKING_PATH : package_path();

        if (! defined('TESTBENCH_WORKING_PATH')) {
            define('TESTBENCH_WORKING_PATH', $workingPath);
        }

        static::exportAbsoluteComposerVendorDirectory($workingPath);

        static::loadConfigFromYaml($configurationPath ?? static::resolveConfigurationPath($workingPath));

        if (defined('BASE_PATH')) {
            return;
        }

        /** @var ConfigContract $configuration */
        $configuration = static::$configuration;

        // Testbench commands run directly on an explicit or configured skeleton. Tests
        // and the default skeleton use a disposable copy.
        if (is_testbench_cli()
            && ($commandBasePath = static::commandApplicationBasePath($configuration, $workingPath)) !== null) {
            define('BASE_PATH', $commandBasePath);

            return;
        }

        $sourcePath = testbench_path('hypervel');
        if (static::$configuration?->offsetExists('hypervel') === true && is_string(static::$configuration['hypervel'])) {
            $sourcePath = static::$configuration['hypervel'];
        }

        $basePath = static::resolveRuntimeBasePath($sourcePath, $workingPath);

        define('BASE_PATH', $basePath);
    }

    /**
     * Get the configuration attributes as an array.
     *
     * @return array<string, mixed>
     */
    public static function getConfig(): array
    {
        return static::$configuration instanceof Config
            ? static::$configuration->getAttributes()
            : [];
    }

    /**
     * Get the cached configuration instance.
     */
    public static function getConfiguration(): ?ConfigContract
    {
        return static::$configuration;
    }

    /**
     * Determine if the given path is the disposable runtime copy created by this process.
     *
     * Remote child processes and predefined base paths use a runtime they do not own.
     */
    public static function ownsRuntimePath(string $path): bool
    {
        if (static::$runtimePath === null) {
            return false;
        }

        $runtimePath = realpath(static::$runtimePath);

        return $runtimePath !== false && realpath($path) === $runtimePath;
    }

    /**
     * Get the skeleton directory the runtime copy created by this process was made from.
     *
     * Static analysis tracks a copied file through its skeleton source, because the copy is
     * deleted when the process exits.
     */
    public static function runtimeSourcePath(): ?string
    {
        return static::$runtimeSourcePath;
    }

    /**
     * Get the working package's vendor directory, which the runtime copy created by this process links
     * when its skeleton has none.
     */
    public static function runtimeVendorPath(): ?string
    {
        return static::$runtimeVendorPath;
    }

    /**
     * Determine if the given path is a disposable runtime copy.
     *
     * A remote child may borrow its parent's copy; the parent reports that when it
     * starts the child. Borrowing a copy does not make the child its owner.
     */
    public static function isRuntimeCopy(string $path): bool
    {
        if (static::ownsRuntimePath($path)) {
            return true;
        }

        $parentBasePath = static::parentBasePath();
        $isCopy = ($_SERVER['TESTBENCH_RUNTIME_COPY'] ?? $_ENV['TESTBENCH_RUNTIME_COPY'] ?? null) === '(true)';

        if ($parentBasePath === null || ! $isCopy) {
            return false;
        }

        $resolvedParentBasePath = realpath($parentBasePath);

        return $resolvedParentBasePath !== false && realpath($path) === $resolvedParentBasePath;
    }

    /**
     * Get the application base path set explicitly through APP_BASE_PATH.
     *
     * The lookup order matches the framework's base path inference, so the value
     * is found whether or not PHP copies the process environment into $_ENV.
     */
    public static function explicitApplicationBasePath(): ?string
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the base path is needed before the application exists)
        $basePath = $_ENV['APP_BASE_PATH'] ?? $_SERVER['APP_BASE_PATH'] ?? Env::get('APP_BASE_PATH');

        return is_string($basePath) && $basePath !== '' ? $basePath : null;
    }

    /**
     * Get the persistent application base path a Testbench command runs on.
     *
     * An explicit APP_BASE_PATH takes precedence over the configured skeleton. Tests
     * never use the configured skeleton directly; they run on a disposable copy.
     */
    public static function commandApplicationBasePath(ConfigContract $config, string $workingPath): ?string
    {
        return static::explicitApplicationBasePath()
            ?? transform_relative_path($config['hypervel'] ?? null, $workingPath);
    }

    /**
     * Get the filesystem instance.
     */
    protected static function getFilesystem(): Filesystem
    {
        if (static::$filesystem) {
            return static::$filesystem;
        }

        return static::$filesystem = new Filesystem;
    }

    /**
     * Load and cache the configuration from the Yaml file.
     *
     * @param array<string, mixed> $defaults
     */
    protected static function loadConfigFromYaml(string $workingPath, ?string $filename = 'testbench.yaml', array $defaults = []): void
    {
        static::$configuration = Config::cacheFromYaml($workingPath, $filename, $defaults);
    }

    /**
     * Resolve the directory that owns the active testbench.yaml file.
     */
    public static function resolveConfigurationPath(string $workingPath): string
    {
        if (static::hasConfigurationFile($workingPath)) {
            return $workingPath;
        }

        return Composer::rootPackage()['name'] === 'hypervel/components'
            ? testbench_path()
            : $workingPath;
    }

    /**
     * Determine if the given path contains a testbench configuration file.
     */
    protected static function hasConfigurationFile(string $workingPath, string $filename = 'testbench.yaml'): bool
    {
        foreach ([$filename, "{$filename}.example", "{$filename}.dist"] as $candidate) {
            if (static::getFilesystem()->isFile(join_paths($workingPath, $candidate))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Make a relative COMPOSER_VENDOR_DIR absolute against the package root.
     *
     * Applications run from a runtime copy or skeleton, including child processes that
     * inherit this environment such as the skeleton's artisan, resolve a relative value
     * against their own base path rather than the package root.
     */
    protected static function exportAbsoluteComposerVendorDirectory(string $workingPath): void
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (Composer sets this in the process environment)
        $vendorPath = Env::get('COMPOSER_VENDOR_DIR');

        if (! is_string($vendorPath) || $vendorPath === '' || str_starts_with($vendorPath, '/')) {
            return;
        }

        $vendorPath = Composer::vendorPath($workingPath);

        putenv("COMPOSER_VENDOR_DIR={$vendorPath}");
        $_ENV['COMPOSER_VENDOR_DIR'] = $vendorPath;
        $_SERVER['COMPOSER_VENDOR_DIR'] = $vendorPath;
    }

    /**
     * Create a disposable runtime copy of the skeleton directory.
     *
     * Tests write generated files (make:provider, make:model, etc.) and mutate
     * bootstrap/providers.php into the app's basePath. By copying the skeleton
     * to a temp directory and using that as BASE_PATH, the committed skeleton
     * stays clean. The copy is deleted on shutdown.
     */
    protected static function createRuntimeCopy(string $sourcePath, string $workingPath): string
    {
        $token = ParallelTesting::processToken() ?? 'default';
        $pid = posix_getpid();
        $parentPid = posix_getppid();
        // Normalize the temp dir so that BASE_PATH matches paths derived via
        // realpath(). On macOS, sys_get_temp_dir() returns /var/folders/...
        // but glob() resolves symlinks to /private/var/folders/..., causing
        // BASE_PATH to differ from app->basePath() in test assertions.
        $tempDir = realpath(sys_get_temp_dir()) ?: sys_get_temp_dir();
        $runtimePath = $tempDir . "/hypervel-components-testbench-{$token}-{$pid}";

        $filesystem = static::getFilesystem();
        $vendorPath = Composer::vendorPath($workingPath);

        static::purgeStaleRuntimeCopies($tempDir, $pid);

        $reusesActivePath = $runtimePath === static::$runtimePath
            && $filesystem->isDirectory($runtimePath);

        if (! $reusesActivePath && $filesystem->exists($runtimePath)) {
            throw new RuntimeException("Unable to create the Testbench runtime copy because [{$runtimePath}] already exists.");
        }

        try {
            if (! $reusesActivePath
                && ! $filesystem->makeDirectory($runtimePath, 0700, recursive: true, force: true)) {
                throw new RuntimeException("Unable to create runtime path [{$runtimePath}].");
            }

            if (! static::copySkeleton($filesystem, $sourcePath, $runtimePath, $vendorPath)) {
                throw new RuntimeException("Unable to create the Testbench runtime copy at [{$runtimePath}].");
            }

            if (Env::has('TESTBENCH_PACKAGE_TESTER')) {
                static::copyPackageEnvironmentFile($filesystem, $runtimePath, $workingPath);
            }

            $startIdentity = static::processStartIdentity($pid);

            if ($startIdentity !== null) {
                $filesystem->replace(
                    join_paths($runtimePath, static::RUNTIME_PROCESS_MARKER),
                    json_encode([
                        'pid' => $pid,
                        'parent_pid' => $parentPid,
                        'started_at' => $startIdentity,
                    ], JSON_THROW_ON_ERROR),
                    0600,
                );
            }
        } catch (Throwable $exception) {
            if (! $reusesActivePath) {
                try {
                    static::deleteRuntimeDirectory($runtimePath);
                } catch (Throwable) {
                    // Preserve the runtime-creation failure when rollback also fails.
                }
            }

            throw $exception;
        }

        static::$runtimePath = $runtimePath;
        static::$runtimeSourcePath = $sourcePath;
        static::$runtimeVendorPath = $vendorPath;

        register_shutdown_function(static function () use ($pid): void {
            // A forked child inherits this callback but owns no runtime copy.
            if (posix_getpid() !== $pid) {
                return;
            }

            static::deleteRuntimeCopy();
        });

        return $runtimePath;
    }

    /**
     * Copy the skeleton into the runtime copy.
     *
     * Preserve a configured skeleton's vendor link, or link the package's dependencies
     * when the skeleton has none. Each worker can then discover installed packages
     * without changing the shared skeleton or copying its dependencies.
     */
    protected static function copySkeleton(Filesystem $filesystem, string $sourcePath, string $runtimePath, string $workingVendorPath): bool
    {
        $vendorPath = join_paths($sourcePath, 'vendor');

        if (! is_symlink($vendorPath)) {
            if (! $filesystem->copyDirectory($sourcePath, $runtimePath)) {
                return false;
            }

            $target = join_paths($runtimePath, 'vendor');

            if (! file_exists($target) && ! is_symlink($target) && is_dir($workingVendorPath)) {
                return $filesystem->link($workingVendorPath, $target) !== false && is_symlink($target);
            }

            return true;
        }

        $vendorTarget = realpath($vendorPath);

        if ($vendorTarget === false) {
            throw new RuntimeException("Unable to resolve the skeleton's vendor link [{$vendorPath}].");
        }

        foreach (new FilesystemIterator($sourcePath, FilesystemIterator::SKIP_DOTS) as $item) {
            /** @var SplFileInfo $item */
            $target = join_paths($runtimePath, $item->getBasename());

            $copied = match (true) {
                // A reused runtime keeps its own vendor link; booting the application checks it.
                $item->getBasename() === 'vendor' => is_symlink($target) || ($filesystem->link($vendorTarget, $target) !== false && is_symlink($target)),
                $item->isDir() => $filesystem->copyDirectory($item->getPathname(), $target),
                default => $filesystem->copy($item->getPathname(), $target),
            };

            if (! $copied) {
                return false;
            }
        }

        return true;
    }

    /**
     * Purge stale runtime copies left by interrupted test processes.
     */
    protected static function purgeStaleRuntimeCopies(string $tempDirectory, int $pid): void
    {
        // The lock file must persist: unlinking it could let concurrent sweepers
        // lock different inodes and enter the critical section together.
        $lockPath = $tempDirectory . '/.hypervel-testbench-purge-' . posix_getuid() . '.lock';
        $lock = @fopen($lockPath, 'c');

        if ($lock === false) {
            throw new RuntimeException("Unable to open the Testbench runtime purge lock at [{$lockPath}].");
        }

        try {
            // Concurrent bootstraps would otherwise delete the same stale tree
            // recursively and fail as sibling directories disappear mid-walk.
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException("Unable to acquire the Testbench runtime purge lock at [{$lockPath}].");
            }

            $filesystem = static::getFilesystem();

            // A dir is stale when its owning PID is dead, reused by this process
            // without being the active copy, or an identity-matched orphaned
            // serve master whose parent exited.
            foreach (glob(glob_quote($tempDirectory) . '/hypervel-components-testbench-*') ?: [] as $staleDirectory) {
                if (! $filesystem->isDirectory($staleDirectory)) {
                    continue;
                }

                if ($staleDirectory === static::$runtimePath) {
                    continue;
                }

                $stalePid = (int) substr($staleDirectory, strrpos($staleDirectory, '-') + 1);

                if ($stalePid > 0 && $stalePid !== $pid && posix_kill($stalePid, 0)) {
                    if (static::isOrphanedServeProcess($stalePid, $staleDirectory)) {
                        static::killProcessTree($stalePid);
                    } else {
                        continue;
                    }
                }

                static::deleteRuntimeDirectory($staleDirectory);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Copy the package or workbench environment file into the runtime copy.
     */
    protected static function copyPackageEnvironmentFile(Filesystem $filesystem, string $runtimePath, string $workingPath): void
    {
        $environmentFile = (new EnvironmentFile($filesystem))->packageOrSkeletonFallback(
            workingPath: $workingPath,
            appBasePath: $runtimePath,
            filename: static::testbenchEnvironmentFile(),
        );

        if ($environmentFile !== null
            && ! $filesystem->copy($environmentFile, join_paths($runtimePath, '.env'))) {
            throw new RuntimeException('Unable to copy the Testbench environment file.');
        }
    }

    /**
     * Determine the active Testbench environment file name.
     */
    protected static function testbenchEnvironmentFile(): string
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (selects the environment file before it loads)
        $environmentFile = Env::get('TESTBENCH_ENVIRONMENT_FILENAME', '.env');

        return is_string($environmentFile) && $environmentFile !== ''
            ? $environmentFile
            : '.env';
    }

    /**
     * Resolve the runtime base path for the current process.
     */
    protected static function resolveRuntimeBasePath(string $sourcePath, string $workingPath): string
    {
        return static::parentBasePath() ?? static::createRuntimeCopy($sourcePath, $workingPath);
    }

    /**
     * Get the parent's base path that a remote child process shares.
     */
    protected static function parentBasePath(): ?string
    {
        $parentBasePath = $_SERVER['TESTBENCH_BASE_PATH'] ?? $_ENV['TESTBENCH_BASE_PATH'] ?? null;
        $isRemoteProcess = ($_SERVER['TESTBENCH_PACKAGE_REMOTE'] ?? $_ENV['TESTBENCH_PACKAGE_REMOTE'] ?? null) === '(true)';

        return $isRemoteProcess && is_string($parentBasePath) && static::getFilesystem()->isDirectory($parentBasePath)
            ? $parentBasePath
            : null;
    }

    /**
     * Delete the disposable runtime copy.
     */
    protected static function deleteRuntimeCopy(): void
    {
        if (static::$runtimePath === null) {
            return;
        }

        static::deleteRuntimeDirectory(static::$runtimePath);

        static::$runtimePath = null;
        static::$runtimeSourcePath = null;
        static::$runtimeVendorPath = null;
    }

    /**
     * Delete a runtime copy on a best-effort basis.
     *
     * Callers that require the path to be absent must verify that postcondition.
     */
    protected static function deleteRuntimeDirectory(string $directory): void
    {
        $filesystem = static::getFilesystem();

        if (! $filesystem->isDirectory($directory)) {
            return;
        }

        $filesystem->deleteDirectory($directory);
    }

    /**
     * Determine if the given PID is an orphaned serve process.
     *
     * A container launcher can itself be PID 1. Only reap a server that
     * moved to PID 1 after bootstrap and still matches the runtime.
     */
    protected static function isOrphanedServeProcess(int $pid, string $runtimeDir): bool
    {
        if ($pid <= 0 || ! posix_kill($pid, 0)) {
            return false;
        }

        // Check PPID = 1 (orphaned) via /proc on Linux.
        $statusFile = "/proc/{$pid}/status";

        if (is_readable($statusFile)) {
            $contents = @file_get_contents($statusFile);

            if ($contents !== false && preg_match('/^PPid:\s+(\d+)$/m', $contents, $matches)) {
                if ((int) $matches[1] !== 1) {
                    return false;
                }
            } else {
                return false;
            }
        } else {
            // Fallback for macOS: use ps to check PPID.
            $output = [];
            exec("ps -o ppid= -p {$pid} 2>/dev/null", $output);

            if (! isset($output[0]) || (int) trim($output[0]) !== 1) {
                return false;
            }
        }

        return static::matchesServeProcessIdentity($pid, $runtimeDir);
    }

    /**
     * Determine whether a process identity matches a Testbench serve runtime.
     */
    protected static function matchesServeProcessIdentity(int $pid, string $runtimeDir): bool
    {
        // The pid file proves a Swoole server booted from this runtime rather than a test worker.
        $pidFile = join_paths($runtimeDir, 'storage/framework/hypervel.pid');
        $pidContents = @file_get_contents($pidFile);

        if ($pidContents === false
            || ! ctype_digit($pidContents = trim($pidContents))
            || (int) $pidContents !== $pid
        ) {
            return false;
        }

        $marker = @file_get_contents(join_paths($runtimeDir, static::RUNTIME_PROCESS_MARKER));

        if ($marker === false) {
            return false;
        }

        try {
            $identity = json_decode($marker, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        if (! is_array($identity)
            || count($identity) !== 3
            || ($identity['pid'] ?? null) !== $pid
            || ! is_int($identity['parent_pid'] ?? null)
            || $identity['parent_pid'] <= 1
            || ! is_string($startedAt = $identity['started_at'] ?? null)
            || $startedAt === ''
        ) {
            return false;
        }

        $currentStartIdentity = static::processStartIdentity($pid);

        return $currentStartIdentity !== null
            && hash_equals($startedAt, $currentStartIdentity);
    }

    /**
     * Read the OS identity of the process incarnation.
     *
     * Linux exposes the start clock tick exactly. macOS `lstart` has one-second
     * resolution, the most precise portable process-start identity available there.
     */
    protected static function processStartIdentity(int $pid): ?string
    {
        if (is_dir('/proc')) {
            $path = "/proc/{$pid}/stat";

            if (! is_readable($path)
                || ($contents = @file_get_contents($path)) === false
                || ($commandEnd = strrpos($contents, ')')) === false
            ) {
                return null;
            }

            $fields = preg_split('/\s+/', trim(substr($contents, $commandEnd + 1)));
            $startedAt = $fields[19] ?? null;

            return is_string($startedAt) && ctype_digit($startedAt)
                ? $startedAt
                : null;
        }

        $output = [];
        exec("ps -p {$pid} -o lstart= 2>/dev/null", $output);
        $startedAt = trim(implode(' ', $output));

        return $startedAt !== '' ? $startedAt : null;
    }

    /**
     * Kill a process and all its descendants.
     *
     * Collects the full descendant tree first (single /proc scan), then
     * kills leaves before parents to avoid re-parenting races where killing
     * a parent causes its children to be adopted by init before we can
     * find them.
     */
    protected static function killProcessTree(int $pid): void
    {
        $descendants = static::collectDescendants($pid);

        // Kill leaves first (reverse of parent-before-children order).
        foreach (array_reverse($descendants) as $descendantPid) {
            if (posix_kill($descendantPid, 0)) {
                posix_kill($descendantPid, SIGKILL);
            }
        }

        // Kill the root process itself.
        if (posix_kill($pid, 0)) {
            posix_kill($pid, SIGKILL);
        }
    }

    /**
     * Collect all descendant PIDs of the given PID in depth-first order.
     *
     * Scans /proc once to build a PID→children map, then walks the subtree.
     * Returns PIDs in parent-before-children order.
     *
     * @return array<int, int>
     */
    protected static function collectDescendants(int $rootPid): array
    {
        $childrenMap = static::buildChildrenMap();
        $descendants = [];

        $stack = $childrenMap[$rootPid] ?? [];

        while ($stack !== []) {
            $pid = array_pop($stack);
            $descendants[] = $pid;

            foreach ($childrenMap[$pid] ?? [] as $childPid) {
                $stack[] = $childPid;
            }
        }

        return $descendants;
    }

    /**
     * Build a map of PID → direct child PIDs by scanning /proc once.
     *
     * @return array<int, array<int, int>>
     */
    protected static function buildChildrenMap(): array
    {
        $map = [];

        if (is_dir('/proc')) {
            foreach (scandir('/proc') as $entry) {
                if (! ctype_digit($entry)) {
                    continue;
                }

                $statusFile = "/proc/{$entry}/status";
                if (! is_readable($statusFile)) {
                    continue;
                }

                $contents = @file_get_contents($statusFile);
                if ($contents === false) {
                    continue;
                }

                if (preg_match('/^PPid:\s+(\d+)$/m', $contents, $matches)) {
                    $map[(int) $matches[1]][] = (int) $entry;
                }
            }

            return $map;
        }

        // Fallback for macOS: use ps to get all PID/PPID pairs.
        $output = [];
        exec('ps -eo pid=,ppid= 2>/dev/null', $output);

        foreach ($output as $line) {
            if (preg_match('/^(\d+)\s+(\d+)$/', trim($line), $matches) === 1) {
                $map[(int) $matches[2]][] = (int) $matches[1];
            }
        }

        return $map;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$configuration = null;
        // The runtime paths and filesystem are process-wide infrastructure:
        // runtimePath must survive until shutdown cleanup, and Filesystem is reusable.
    }
}
