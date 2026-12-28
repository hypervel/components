<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Closure;
use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Traits\GuardsProcessOutput;
use JsonException;
use RuntimeException;
use stdClass;
use Stringable;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

use function array_key_exists;
use function array_keys;
use function array_merge;
use function call_user_func;
use function clearstatcache;
use function explode;
use function fileperms;
use function get_object_vars;
use function is_array;
use function is_file;
use function is_null;
use function is_string;
use function preg_match;
use function realpath;
use function reset;
use function str_starts_with;

class Composer
{
    use GuardsProcessOutput;

    /**
     * The filesystem instance.
     */
    protected Filesystem $files;

    /**
     * The working path to regenerate from.
     */
    protected ?string $workingPath;

    /**
     * The cached Composer autoloader instance.
     *
     * Static because AOP proxy generation needs autoloader access
     * during bootstrap, before the container is available. This is
     * Hypervel-specific — Laravel doesn't manage the autoloader.
     */
    protected static ?ClassLoader $classLoader = null;

    /**
     * Create a new Composer manager instance.
     */
    public function __construct(Filesystem $files, ?string $workingPath = null)
    {
        $this->files = $files;
        $this->workingPath = $workingPath;
    }

    /**
     * Determine if the given Composer package is installed.
     *
     * @throws JsonException
     * @throws RuntimeException
     */
    public function hasPackage(string $package): bool
    {
        $composer = Json::decode($this->files->get($this->findComposerFile()));

        return array_key_exists($package, $composer['require'] ?? [])
            || array_key_exists($package, $composer['require-dev'] ?? []);
    }

    /**
     * Install the given Composer packages into the application.
     *
     * @param array<int, string> $packages
     */
    public function requirePackages(array $packages, bool $dev = false, Closure|OutputInterface|null $output = null, ?string $composerBinary = null): bool
    {
        $command = (new Collection([
            ...$this->findComposer($composerBinary),
            'require',
            ...$packages,
        ]))
            ->when($dev, function ($command) {
                $command->push('--dev');
            })->all();

        $process = $this->getProcess($command, ['COMPOSER_MEMORY_LIMIT' => '-1']);

        return $process->run($this->guardProcessOutput(
            $process,
            $output instanceof OutputInterface
                ? function ($type, $line) use ($output) {
                    $output->write('    ' . $line);
                } : $output
        )) === 0;
    }

    /**
     * Remove the given Composer packages from the application.
     *
     * @param array<int, string> $packages
     */
    public function removePackages(array $packages, bool $dev = false, Closure|OutputInterface|null $output = null, ?string $composerBinary = null): bool
    {
        $command = (new Collection([
            ...$this->findComposer($composerBinary),
            'remove',
            ...$packages,
        ]))
            ->when($dev, function ($command) {
                $command->push('--dev');
            })->all();

        $process = $this->getProcess($command, ['COMPOSER_MEMORY_LIMIT' => '-1']);

        return $process->run($this->guardProcessOutput(
            $process,
            $output instanceof OutputInterface
                ? function ($type, $line) use ($output) {
                    $output->write('    ' . $line);
                } : $output
        )) === 0;
    }

    /**
     * Modify the "composer.json" file contents using the given callback.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $callback
     *
     * @throws JsonException
     * @throws RuntimeException
     */
    public function modify(callable $callback): void
    {
        $composerFile = $this->findComposerFile();
        $contents = $this->files->get($composerFile);

        $composer = Json::decode($contents);
        $updatedComposer = call_user_func($callback, $composer);
        $encodedComposer = Json::encode(
            $this->preserveEmptyObjects($updatedComposer, Json::decode($contents, assoc: false)),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ) . "\n";
        $fileMode = $this->fileMode($composerFile);

        $this->files->replace(
            $composerFile,
            $encodedComposer,
            $fileMode,
        );
    }

    /**
     * Restore empty JSON objects that were decoded to associative arrays.
     */
    protected function preserveEmptyObjects(mixed $updated, mixed $original): mixed
    {
        if (! is_array($updated)) {
            return $updated;
        }

        if ($updated === []) {
            return $original instanceof stdClass ? new stdClass : [];
        }

        if ($original instanceof stdClass) {
            $original = get_object_vars($original);
        }

        if (! is_array($original)) {
            return $updated;
        }

        foreach ($updated as $key => $value) {
            if (is_array($value) && isset($original[$key])) {
                $updated[$key] = $this->preserveEmptyObjects($value, $original[$key]);
            }
        }

        return $updated;
    }

    /**
     * Regenerate the Composer autoloader files.
     *
     * @param array<string>|string $extra
     */
    public function dumpAutoloads(string|array $extra = '', ?string $composerBinary = null): int
    {
        $extra = $extra ? (array) $extra : [];

        $command = array_merge($this->findComposer($composerBinary), ['dump-autoload'], $extra);

        return $this->getProcess($command)->run();
    }

    /**
     * Regenerate the optimized Composer autoloader files.
     */
    public function dumpOptimized(?string $composerBinary = null): int
    {
        return $this->dumpAutoloads('--optimize', $composerBinary);
    }

    /**
     * Get the Composer binary / command for the environment.
     *
     * @return array<string>
     */
    public function findComposer(?string $composerBinary = null): array
    {
        if (! is_null($composerBinary) && $this->files->exists($composerBinary)) {
            return [$this->phpBinary(), $composerBinary];
        }
        if ($this->files->exists($this->workingPath . '/composer.phar')) {
            return [$this->phpBinary(), 'composer.phar'];
        }

        return ['composer'];
    }

    /**
     * Get the path to the "composer.json" file.
     *
     * @throws RuntimeException
     */
    protected function findComposerFile(): string
    {
        $composerFile = "{$this->workingPath}/composer.json";

        if (! $this->files->exists($composerFile)) {
            throw new RuntimeException("Unable to locate `composer.json` file at [{$this->workingPath}].");
        }

        return $composerFile;
    }

    /**
     * Get the basic permission bits for the Composer file.
     */
    protected function fileMode(string $path): int
    {
        clearstatcache(true, $path);

        $mode = @fileperms($path);

        if ($mode === false) {
            throw new RuntimeException("Unable to read permissions for Composer file [{$path}].");
        }

        return $mode & 0777;
    }

    /**
     * Get the PHP binary.
     */
    protected function phpBinary(): string
    {
        return php_binary();
    }

    /**
     * Get a new Symfony process instance.
     *
     * @param array<string> $command
     * @param array<string, false|string|Stringable> $env
     */
    protected function getProcess(array $command, array $env = []): Process
    {
        return (new Process($command, $this->workingPath, $env))->setTimeout(null);
    }

    /**
     * Set the working path used by the class.
     *
     * @return $this
     *
     * @throws RuntimeException
     */
    public function setWorkingPath(string $path): static
    {
        $this->workingPath = realpath($path) ?: throw new RuntimeException("Unable to resolve the Composer working path [{$path}].");

        return $this;
    }

    /**
     * Get the version of Composer.
     */
    public function getVersion(): ?string
    {
        $command = array_merge($this->findComposer(), ['-V', '--no-ansi']);

        $process = $this->getProcess($command);

        $process->run();

        $output = $process->getOutput();

        if (preg_match('/(\d+(\.\d+){2})/', $output, $version)) {
            return $version[1];
        }

        return explode(' ', $output)[2] ?? null;
    }

    /**
     * Get the Composer autoloader instance.
     *
     * Static because AOP proxy generation needs autoloader access
     * during bootstrap, before the container is available.
     */
    public static function getLoader(): ClassLoader
    {
        return static::$classLoader ??= static::findLoader();
    }

    /**
     * Set the Composer autoloader instance.
     *
     * Swaps the cached Composer loader for the worker lifetime and affects
     * every subsequent class-map registration.
     */
    #[TestsOnly]
    public static function setLoader(ClassLoader $classLoader): ClassLoader
    {
        return static::$classLoader = $classLoader;
    }

    /**
     * Find the application Composer autoloader registered with a vendor directory.
     *
     * A tool shipped as a PHAR, such as PHPStan, registers its own autoloader first, so a
     * loader outside a PHAR is preferred.
     */
    protected static function findLoader(): ClassLoader
    {
        $loaders = ClassLoader::getRegisteredLoaders();

        foreach ($loaders as $vendorDirectory => $loader) {
            if (! str_starts_with($vendorDirectory, 'phar://')) {
                return $loader;
            }
        }

        if ($loaders !== []) {
            return reset($loaders);
        }

        throw new RuntimeException('Composer loader not found.');
    }

    /**
     * Get the root package of the application's Composer installation.
     *
     * A tool shipped as a PHAR, such as PHPStan, registers its own installation first, so
     * InstalledVersions::getRootPackage() returns the tool's. The first installation outside
     * a PHAR is preferred.
     *
     * @return array{name: string, pretty_version: string, version: string, reference: null|string, type: string, install_path: string, aliases: string[], dev: bool}
     */
    public static function rootPackage(): array
    {
        foreach (InstalledVersions::getAllRawData() as $installed) {
            if (! str_starts_with($installed['root']['install_path'], 'phar://')) {
                return $installed['root'];
            }
        }

        return InstalledVersions::getRootPackage();
    }

    /**
     * Get the vendor directory of the Composer install rooted at the given path.
     *
     * The loaded install records its own root, so a vendor directory chosen through
     * project or global configuration, or while installing, needs no Composer
     * configuration parsing. A relative COMPOSER_VENDOR_DIR is relative to the root.
     */
    public static function vendorPath(string $rootPath): string
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (Composer sets this in the process environment)
        $vendorPath = Env::get('COMPOSER_VENDOR_DIR');

        if (is_string($vendorPath) && $vendorPath !== '') {
            return str_starts_with($vendorPath, '/') ? $vendorPath : $rootPath . '/' . $vendorPath;
        }

        $root = realpath($rootPath);

        if ($root !== false) {
            $loaders = ClassLoader::getRegisteredLoaders();

            // The default layout needs no installed.php read, which is large and runs
            // whenever an application builds its package manifest.
            $defaultVendorDirectory = realpath($rootPath . '/vendor');

            if ($defaultVendorDirectory !== false && isset($loaders[$defaultVendorDirectory])) {
                return $rootPath . '/vendor';
            }

            foreach (array_keys($loaders) as $vendorDirectory) {
                $installedPath = $vendorDirectory . '/composer/installed.php';

                if (! is_file($installedPath)) {
                    continue;
                }

                /** @var array{root: array{install_path: string}} $installed */
                $installed = require $installedPath;

                if (realpath($installed['root']['install_path']) === $root) {
                    return $vendorDirectory;
                }
            }
        }

        return $rootPath . '/vendor';
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$classLoader = null;
    }
}
