<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Support;

use Dotenv\Parser\Parser as DotenvParser;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Di\Bootstrap\GenerateProxies;
use Hypervel\Foundation\Configuration\ApplicationEntry;
use Hypervel\Foundation\PackageManifest;
use Hypervel\PHPStan\Reflection\SourceFiles;
use Hypervel\PHPStan\RuntimeInputsResultCacheValueExtension;
use Hypervel\Support\Composer;
use Hypervel\Support\Modules\ModuleRegistry;
use LogicException;
use PHPStan\Analyser\DeclarationDependencyTracker;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use ReflectionClass;

use function array_keys;
use function array_map;
use function array_pop;
use function array_values;
use function dirname;
use function explode;
use function file_get_contents;
use function get_declared_classes;
use function get_declared_interfaces;
use function get_declared_traits;
use function get_included_files;
use function is_file;
use function json_decode;
use function preg_match;
use function realpath;
use function rtrim;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * The inputs the booted application was built from, declared as one dependency by everything
 * that reads the booted application.
 *
 * Bindings, macros, drivers, commands and registrations come from code the boot ran, which no
 * analyzed file references, so the files the boot loaded and the environment variables it can
 * read are tracked instead.
 *
 * @internal
 */
#[AutowiredService]
class RuntimeInputs
{
    /**
     * The application the analyzer booted.
     */
    protected static ?Application $application = null;

    /**
     * The files loaded once the application had booted.
     *
     * @var list<string>
     */
    protected static array $includedFiles = [];

    /**
     * The lowercased names of the classes, interfaces and traits loaded once the application had booted.
     *
     * Analysis loads more classes, which would make keys differ between processes.
     *
     * @var array<string, true>
     */
    protected static array $classes = [];

    /**
     * The files declaring the classes, interfaces and traits loaded once the application had booted.
     *
     * @var array<string, true>
     */
    protected static array $classFiles = [];

    private static string $environmentFile;

    private static bool $packageApplication;

    /** @var list<string> */
    private static array $entryPaths;

    /**
     * The value-dependency key, built on first use.
     */
    private ?string $key = null;

    /**
     * The value-dependency key of the view directories' file names, built on first use.
     */
    private ?string $viewsKey = null;

    /**
     * The tracked source files of each class below a base class.
     *
     * @var array<string, list<string>>
     */
    private array $classSources = [];

    /**
     * Create a new runtime inputs instance.
     */
    public function __construct(
        private ReflectionProvider $reflectionProvider,
        private DeclarationDependencyTracker $declarationDependencyTracker,
        private EnvironmentVariableScanner $environmentVariableScanner,
        private ConfigSourceResolver $configSourceResolver,
        private RuntimeInputsResultCacheValueExtension $valueExtension,
        #[AutowiredParameter(ref: '%tmpDir%')]
        private string $tmpDir,
    ) {
    }

    /**
     * Capture what the boot loaded.
     *
     * Called by the analyzer's bootstrap file once the application has booted, before
     * analysis loads anything else.
     */
    public static function captureBoot(Application $app, string $environmentFile, ApplicationEntry $entry): void
    {
        static::$application = $app;
        // PHPStan checks the previous run's dependencies before boot regenerates proxies.
        $sources = GenerateProxies::proxySources();
        static::$includedFiles = get_included_files();
        if ($sources !== []) {
            static::$includedFiles = array_map(static fn (string $file): string => $sources[$file] ?? $file, static::$includedFiles);
        }

        self::$environmentFile = $environmentFile;
        self::$packageApplication = $entry->package;
        self::$entryPaths = $entry->checkedPaths;

        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $class) {
            static::$classes[strtolower($class)] = true;
            $file = (new ReflectionClass($class))->getFileName();

            if ($file !== false) {
                static::$classFiles[$sources[$file] ?? $file] = true;
            }
        }
    }

    public function isPackageApplication(): bool
    {
        return self::$packageApplication;
    }

    /**
     * Declare that the analysis of the current file, or what a class declares, depends on the booted application.
     *
     * @param ClassReflection|(DependencyTracker&Scope) $dependent
     */
    public function track(Scope|ClassReflection $dependent): void
    {
        if ($dependent instanceof ClassReflection) {
            $this->declarationDependencyTracker->trackValueDependency($dependent, RuntimeInputsResultCacheValueExtension::class, $this->key());
        } else {
            $dependent->trackValueDependency(RuntimeInputsResultCacheValueExtension::class, $this->key());
        }
    }

    /**
     * Declare that the dependent depends on what a class the booted application selected declares.
     *
     * Resolving a binding can load its class after boot, outside the runtime inputs, and a
     * declared type is read without loading its class at all.
     *
     * @param ClassReflection|(DependencyTracker&Scope) $dependent
     */
    public function trackClass(Scope|ClassReflection $dependent, string $className): void
    {
        if ($dependent instanceof ClassReflection) {
            $this->declarationDependencyTracker->trackClassDependency($dependent, $className);
        } else {
            $dependent->trackClassDependency($className);
        }
    }

    /**
     * Declare that the dependent depends on the declarations and code of a class the booted application selected and the analysis runs.
     *
     * Method bodies and property defaults are not declarations, so the files declaring the class and its
     * parents below the base class, or all of them without one, with their traits and the constants their
     * defaults read, are tracked too.
     *
     * @param ClassReflection|(DependencyTracker&Scope) $dependent
     */
    public function trackSources(Scope|ClassReflection $dependent, string $className, ?string $baseClass): void
    {
        $this->trackClass($dependent, $className);

        $files = $this->classSources[$className . "\0" . $baseClass] ??= SourceFiles::forInstance(
            $this->reflectionProvider,
            $this->reflectionProvider->getClass($className),
            $baseClass,
        );

        foreach ($files as $file) {
            if ($dependent instanceof ClassReflection) {
                $this->declarationDependencyTracker->trackFileDependency($dependent, $file);
            } else {
                $dependent->trackFileDependency($file);
            }
        }
    }

    /**
     * Declare that the dependent depends on which views exist.
     *
     * Only the names of the files in the booted finder's directories matter, so editing a
     * template does not invalidate it. The finder's directories come from the boot.
     *
     * @param ClassReflection|(DependencyTracker&Scope) $dependent
     */
    public function trackViews(Scope|ClassReflection $dependent): void
    {
        $this->track($dependent);

        $this->viewsKey ??= $this->createViewsKey();

        if ($dependent instanceof ClassReflection) {
            $this->declarationDependencyTracker->trackValueDependency($dependent, RuntimeInputsResultCacheValueExtension::class, $this->viewsKey);
        } else {
            $dependent->trackValueDependency(RuntimeInputsResultCacheValueExtension::class, $this->viewsKey);
        }
    }

    /**
     * Declare that the analysis of the current file depends on the names and contents of the files in directories, as the view finder and translation loader read them.
     *
     * Both find files through symlinked directories, which PHPStan's directory dependency does not enter.
     *
     * @param DependencyTracker&Scope $scope
     * @param list<string> $directories
     */
    public function trackLinkedDirectories(Scope $scope, array $directories, string $pattern = '*'): void
    {
        $linkedDirectories = [];

        foreach ($directories as $directory) {
            $linkedDirectories[$this->trimDirectory($directory)] = $pattern;
        }

        $scope->trackValueDependency(RuntimeInputsResultCacheValueExtension::class, $this->valueExtension->createKey(linkedDirectories: $linkedDirectories));
    }

    /**
     * Get the value-dependency key, built once per process.
     */
    private function key(): string
    {
        return $this->key ??= $this->createKey();
    }

    /**
     * Create the value-dependency key of the names of the files in the booted view finder's directories.
     */
    private function createViewsKey(): string
    {
        $finder = $this->application()->make('view')->getFinder();
        $listings = [];
        foreach ([$finder->getPaths(), ...array_values($finder->getHints())] as $paths) {
            foreach ($paths as $directory) {
                $listings[] = $this->trimDirectory($directory);
            }
        }

        return $this->valueExtension->createKey(listings: $listings);
    }

    /**
     * Create the value-dependency key from what the boot loaded.
     */
    private function createKey(): string
    {
        $app = $this->application();
        $analyzerPath = (string) realpath(dirname(__DIR__, 2));
        $tmpPath = realpath($this->tmpDir) ?: $this->tmpDir;
        $rootPath = (string) realpath(Composer::rootPackage()['install_path']);
        $vendorPath = Composer::vendorPath($rootPath);
        $vendorPath = realpath($vendorPath) ?: $vendorPath;
        $pathPackages = $this->pathPackageDirectories($vendorPath);
        [$providerPackages, $providerFiles] = $this->providerSources($app, $vendorPath);

        $files = [];
        $scannedFiles = [];

        foreach (static::$includedFiles as $file) {
            // PHPStan's own files. Its compiled container, in its temporary directory, embeds the
            // run's environment, such as the restart's random PHPRC path, whenever it is recompiled.
            if (str_starts_with($file, 'phar://') || str_starts_with($file, $analyzerPath . '/') || str_starts_with($file, $tmpPath . '/')) {
                continue;
            }

            $package = str_starts_with($file, $vendorPath . '/') ? $this->packageDirectory($file, $vendorPath) : null;

            // A versioned install changes Composer's installed metadata, tracked below, so its files
            // are not hashed. Its scripts, such as framework config files and helpers, still read
            // environment variables, and so can the registration code of a package whose provider
            // the boot ran. Its other classes read the environment at run time, if at all.
            if ($package !== null && ! isset($pathPackages[$package])) {
                if (! isset(static::$classFiles[$file]) || isset($providerPackages[$package]) || isset($providerFiles[$file])) {
                    $scannedFiles[] = $file;
                }

                continue;
            }

            $files[] = $file;
            $scannedFiles[] = $file;
        }

        $manifest = $app->make(PackageManifest::class);
        $vendors = [$vendorPath => true, $manifest->vendorPath => true];
        $presenceDirectories = [];

        foreach (array_keys($vendors) as $vendor) {
            $files[] = $vendor . '/composer/installed.json';
            $files[] = $vendor . '/composer/installed.php';
        }

        $files[] = $manifest->basePath . '/composer.json';
        $files[] = $app->bootstrapPath('providers.php');
        $files[] = $app->getCachedConfigPath();
        $files[] = $app->getCachedPackagesPath();
        $files[] = $app->getCachedRoutesPath();
        $files[] = $app->getCachedEventsPath();

        $directories = [];
        if (! $app->configurationIsCached()) {
            foreach ($this->configSourceResolver->getBootedConfigDirectories() as $directory) {
                $directories[$directory] = ConfigSourceResolver::CONFIG_FILE_PATTERN;
            }
        }

        $presenceFiles = self::$entryPaths;

        // Keep these convention paths in sync with ModulesServiceProvider,
        // EventServiceProvider (Listeners), and InertiaServiceProvider (resources/js/pages).
        foreach ($app->make(ModuleRegistry::class)->all() as $module) {
            $directories[$module->path('config')] = ConfigSourceResolver::CONFIG_FILE_PATTERN;

            foreach (['routes/web.php', 'routes/api.php', 'routes/console.php', 'routes/channels.php'] as $file) {
                $presenceFiles[] = $module->path($file);
            }

            foreach (['resources/views', 'lang', 'database/migrations', 'resources/js/pages'] as $directory) {
                $presenceDirectories[] = $module->path($directory);
            }

            foreach (['View/Components', 'Console/Commands', 'Listeners'] as $directory) {
                $presenceDirectories[] = $module->sourcePath($directory);
            }
        }

        $variables = $this->environmentVariableScanner->scan($scannedFiles, static::$classes);

        return $this->valueExtension->createKey(
            files: [...$files, ...$this->environmentFiles($app)],
            presenceFiles: $presenceFiles,
            presenceDirectories: $presenceDirectories,
            directories: $directories,
            variables: [...$variables['names'], ...$this->interpolatedVariables($app)],
            variablePatterns: $variables['patterns'],
        );
    }

    /**
     * Get the directories of the path-repository packages Composer mirrored into the vendor directory rather than linked.
     *
     * @return array<string, true>
     */
    private function pathPackageDirectories(string $vendorPath): array
    {
        $installed = json_decode((string) file_get_contents($vendorPath . '/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
        $directories = [];

        foreach ($installed['packages'] as $package) {
            if (($package['dist']['type'] ?? null) === 'path') {
                $directories[(string) realpath($vendorPath . '/composer/' . $package['install-path'])] = true;
            }
        }

        return $directories;
    }

    /**
     * Get the vendor package directories that supply a loaded provider, and the files of every
     * loaded provider with its parents and traits.
     *
     * @return array{array<string, true>, array<string, true>}
     */
    private function providerSources(Application $app, string $vendorPath): array
    {
        $pending = array_keys($app->getLoadedProviders());
        $packages = [];
        $files = [];
        $seen = [];

        foreach ($pending as $provider) {
            $file = (string) (new ReflectionClass($provider))->getFileName();

            if (str_starts_with($file, $vendorPath . '/')) {
                $packages[$this->packageDirectory($file, $vendorPath)] = true;
            }
        }

        while (($class = array_pop($pending)) !== null) {
            if (isset($seen[$class])) {
                continue;
            }

            $seen[$class] = true;
            $reflection = new ReflectionClass($class);
            $files[(string) $reflection->getFileName()] = true;
            $parent = $reflection->getParentClass();
            $pending = [...$pending, ...$reflection->getTraitNames(), ...($parent === false ? [] : [$parent->getName()])];
        }

        return [$packages, $files];
    }

    /**
     * Get the directory of the vendor package a vendor file belongs to.
     *
     * Composer installs every package two levels below the vendor directory.
     */
    private function packageDirectory(string $file, string $vendorPath): string
    {
        $segments = explode('/', substr($file, strlen($vendorPath) + 1), 3);

        return $vendorPath . '/' . $segments[0] . '/' . ($segments[1] ?? '');
    }

    /**
     * Get the environment file the boot loaded, if any.
     *
     * LoadEnvironmentVariables skips the file when configuration is cached.
     */
    private function environmentFile(Application $app): ?string
    {
        return $app->configurationIsCached() ? null : self::$environmentFile;
    }

    /**
     * Get the environment files an application boot can load.
     *
     * LoadEnvironmentVariables loads the file named for the incoming APP_ENV when it exists,
     * else the configured file.
     *
     * @return list<string>
     */
    private function environmentFiles(Application $app): array
    {
        $environmentFile = $this->environmentFile($app);

        if ($environmentFile === null) {
            return [];
        }

        $files = [$environmentFile, $app->environmentFilePath()];
        $environment = EnvironmentSnapshot::get('APP_ENV');

        if ($environment !== null && $environment !== '') {
            $files[] = $environmentFile . '.' . $environment;
        }

        return $files;
    }

    /**
     * Get the variables the loaded environment file interpolates, such as DEPLOY_QUEUE in QUEUE_CONNECTION=${DEPLOY_QUEUE}.
     *
     * @return list<string>
     */
    private function interpolatedVariables(Application $app): array
    {
        if ($this->environmentFile($app) === null) {
            return [];
        }

        $file = $app->environmentFilePath();

        if (! is_file($file)) {
            return [];
        }

        $variables = [];

        foreach ((new DotenvParser)->parse((string) file_get_contents($file)) as $entry) {
            if ($entry->getValue()->isEmpty()) {
                continue;
            }

            $value = $entry->getValue()->get();

            foreach ($value->getVars() as $position) {
                // The pattern dotenv's Resolver replaces.
                if (preg_match('/\A\${([a-zA-Z0-9_.]+)}/', substr($value->getChars(), $position), $matches) === 1) {
                    $variables[] = $matches[1];
                }
            }
        }

        return $variables;
    }

    /**
     * Get a directory path without trailing separators, which would shift the digested relative names.
     *
     * A symlinked directory keeps its own path rather than its target's, so the digest follows the link
     * on every run and notices a link pointed somewhere else.
     */
    private function trimDirectory(string $directory): string
    {
        $trimmed = rtrim($directory, '/');

        return $trimmed === '' ? '/' : $trimmed;
    }

    /**
     * Get the booted application.
     */
    private function application(): Application
    {
        return static::$application ?? throw new LogicException('The analyzer bootstrap file did not capture the booted application.');
    }
}
