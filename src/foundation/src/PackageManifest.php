<?php

declare(strict_types=1);

namespace Hypervel\Foundation;

use Exception;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Composer;
use Hypervel\Support\Json;
use Hypervel\Support\Modules\Module;
use RuntimeException;
use UnexpectedValueException;

use function array_change_key_case;
use function array_column;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function basename;
use function class_exists;
use function dirname;
use function hash;
use function Hypervel\Filesystem\glob_quote;
use function in_array;
use function is_array;
use function is_file;
use function is_null;
use function is_string;
use function is_writable;
use function ksort;
use function realpath;
use function rtrim;
use function serialize;
use function str_replace;
use function str_starts_with;
use function var_export;

class PackageManifest
{
    /**
     * The filesystem instance.
     */
    public Filesystem $files;

    /**
     * The Composer project root, which can differ from the writable application directory.
     */
    public string $basePath;

    /**
     * The vendor path.
     */
    public string $vendorPath;

    /**
     * The manifest path.
     */
    public string $manifestPath;

    /** @var null|array<string, array<string, mixed>> Before application-specific exclusions. */
    private ?array $rawManifest = null;

    /** @var array<string, true> */
    private array $ignoredPackages = [];

    public function __construct(
        Filesystem $files,
        string $basePath,
        string $manifestPath,
        private readonly bool $discoverRootPackage = false,
    ) {
        $this->files = $files;
        $this->basePath = $basePath;
        $this->manifestPath = $manifestPath;
        $this->vendorPath = Composer::vendorPath($basePath);
    }

    /** @internal Compare against resolved paths from PHP stack traces and reflection. */
    public function resolvedVendorPath(): string
    {
        return rtrim(realpath($this->vendorPath) ?: $this->vendorPath, DIRECTORY_SEPARATOR);
    }

    /**
     * Get all of the service provider class names for all packages.
     *
     * @return array<int, class-string>
     */
    public function providers(): array
    {
        return $this->config('providers');
    }

    // Package discovery registers providers. Facade classes use ordinary PHP imports.

    /**
     * Get the manifest records of all installed modules, keyed by package name.
     *
     * @return array<string, array<string, mixed>>
     */
    public function modules(): array
    {
        return array_filter(
            $this->getManifest(),
            fn (array $configuration): bool => isset($configuration['module'])
        );
    }

    /**
     * Get the package names of the local modules whose composer.json no longer matches what Composer installed.
     *
     * @return list<string>
     */
    public function outdatedModules(): array
    {
        return array_keys(array_filter($this->modules(), function (array $configuration): bool {
            $module = $configuration['module'];

            if (! $module['local']) {
                return false;
            }

            $installPath = $module['install_path'];
            $modulePath = str_starts_with($installPath, '/')
                ? $installPath
                : "{$this->vendorPath}/composer/{$installPath}";

            $current = static::moduleMetadata(Json::decode(
                $this->files->get("{$modulePath}/composer.json")
            ));

            return $current['checksum'] !== $module['checksum'];
        }));
    }

    /**
     * Get the module directories directly under the given path whose package is not installed.
     *
     * @return array<string, string> the directories keyed by package name
     */
    public function uninstalledModules(string $path): array
    {
        $files = $this->files->glob(glob_quote($path) . '/*/composer.json');

        if ($files === []) {
            return [];
        }

        // The manifest cannot answer this: it leaves out installed packages that are not discovered.
        $installed = array_flip(array_column(
            static::installedPackages($this->files, $this->vendorPath . '/composer/installed.json'),
            'name'
        ));
        $uninstalled = [];

        foreach ($files as $file) {
            $package = Json::decode($this->files->get($file));

            if (($package['type'] ?? null) === Module::PACKAGE_TYPE && ! isset($installed[$package['name']])) {
                $uninstalled[$package['name']] = dirname($file);
            }
        }

        return $uninstalled;
    }

    /**
     * Get all of the values for all packages for the given configuration name.
     *
     * @return array<array-key, mixed>
     */
    public function config(string $key): array
    {
        return (new Collection($this->getManifest()))
            ->flatMap(fn (array $configuration) => (array) ($configuration[$key] ?? []))
            ->filter()
            ->all();
    }

    /**
     * Get the cached version string for a package.
     *
     * Returns the version from the manifest cache, avoiding runtime
     * Composer API calls. Useful for feature gating and compatibility
     * checks in application and package code.
     */
    public function version(string $package): ?string
    {
        $manifest = $this->getManifest();

        return $manifest[$package]['version'] ?? null;
    }

    /**
     * Determine if the given package is installed.
     */
    public function hasPackage(string $package): bool
    {
        return array_key_exists($package, $this->getManifest());
    }

    /**
     * Determine if a package satisfies a version constraint.
     *
     * Uses Composer's semver constraint parser for full constraint
     * support (e.g., "^2.0", ">=1.5 <3.0", "~4.1").
     *
     * Requires `composer/semver` package. Add it to your project:
     * `composer require composer/semver`
     *
     * @throws RuntimeException if composer/semver is not installed
     */
    public function satisfies(string $package, string $constraint): bool
    {
        if (! class_exists(\Composer\Semver\VersionParser::class)) {
            throw new RuntimeException(
                'The composer/semver package is required to use version constraints. Install it with: composer require composer/semver'
            );
        }

        $version = $this->version($package);

        if ($version === null) {
            return false;
        }

        $parser = new \Composer\Semver\VersionParser;

        return $parser->parseConstraints($constraint)
            ->matches($parser->parseConstraints($version));
    }

    /**
     * Get the current package manifest.
     *
     * The raw manifest is cached from disk/build. The runtime ignore list
     * (from ignorePackageDiscoveriesFrom) is applied on every call, so
     * filtering works correctly even when the ignore list changes after
     * the manifest was first loaded (e.g., in test suites).
     *
     * @return array<string, array<string, mixed>>
     */
    protected function getManifest(): array
    {
        if ($this->rawManifest === null && is_file($this->manifestPath)) {
            $manifest = $this->files->getRequire($this->manifestPath);
            $prepared = $this->prepareManifest($manifest);

            if ($prepared !== $manifest) {
                $this->write($prepared);
            }

            $this->rawManifest = $prepared;
        }

        $rawManifest = $this->rawManifest ?? $this->build();

        if ($this->ignoredPackages === []) {
            return $rawManifest;
        }

        return isset($this->ignoredPackages['*']) ? [] : array_diff_key($rawManifest, $this->ignoredPackages);
    }

    /**
     * Get the packages recorded in the Composer metadata file at the given path.
     *
     * @return array<array-key, mixed>
     */
    protected static function installedPackages(Filesystem $files, string $path): array
    {
        if (! $files->exists($path)) {
            return [];
        }

        $installed = Json::decode($files->get($path));

        if (! is_array($installed)) {
            throw new UnexpectedValueException("Composer metadata [{$path}] must contain an array.");
        }

        $installedPackages = array_key_exists('packages', $installed)
            ? $installed['packages']
            : $installed;

        if (! is_array($installedPackages)) {
            throw new UnexpectedValueException("Composer metadata [{$path}] member [packages] must contain an array.");
        }

        return $installedPackages;
    }

    /**
     * Discover installed Hypervel package metadata.
     *
     * @param array<int, string> $baseIgnore
     * @return array<string, array<string, mixed>>
     */
    public static function discoverInstalledPackages(
        Filesystem $files,
        string $vendorPath,
        array $baseIgnore,
        ?string $rootPath = null,
    ): array {
        $root = null;
        if ($rootPath !== null) {
            $root = self::rootComposer($files, $rootPath);
            $extra = static::hypervelExtra($root, "root package in [{$rootPath}/composer.json]");
            if (is_array($extra['dont-discover'] ?? null)) {
                $baseIgnore = [...$baseIgnore, ...$extra['dont-discover']];
            }

            if (! array_key_exists('name', $root) && $extra === [] && ($root['type'] ?? null) !== Module::PACKAGE_TYPE) {
                $root = null;
            }
        }

        if (in_array('*', $baseIgnore, true)) {
            return [];
        }

        $path = $vendorPath . '/composer/installed.json';
        $packages = [];
        $ignore = $baseIgnore;

        $installed = static::installedPackages($files, $path);
        $rootIndex = null;
        if ($root !== null) {
            $installed[] = [...$root, 'install-path' => $rootPath, 'dist' => ['type' => 'path']];
            $rootIndex = array_key_last($installed);
        }

        foreach ($installed as $index => $package) {
            $location = $index === $rootIndex
                ? "root package in [{$rootPath}/composer.json]"
                : "package [{$index}] in [{$path}]";

            if (! is_array($package)) {
                throw new UnexpectedValueException("Composer metadata {$location} must contain an array.");
            }

            $name = static::packageName($package, $location, $vendorPath);

            if (in_array($name, $baseIgnore, true)) {
                continue;
            }

            $version = $package['version'] ?? null;

            if (! is_null($version) && ! is_string($version)) {
                $file = $index === $rootIndex ? $rootPath . '/composer.json' : $path;
                throw new UnexpectedValueException(
                    "Composer metadata package [{$name}] in [{$file}] member [version] must be a string or null."
                );
            }

            $configuration = static::hypervelExtra($package, $location);

            $packages[$name] = [
                ...$configuration,
                'version' => $version,
            ];

            // The module entry comes from Composer metadata only, so a package cannot supply its own.
            if (($package['type'] ?? null) === Module::PACKAGE_TYPE) {
                $packages[$name]['module'] = static::moduleMetadata($package);
            } else {
                unset($packages[$name]['module']);
            }
        }

        foreach ($packages as $configuration) {
            $ignore = array_merge($ignore, (array) ($configuration['dont-discover'] ?? []));
        }

        $ignoreAll = in_array('*', $ignore, true);

        $packages = array_filter(
            $packages,
            fn (int|string $package): bool => ! $ignoreAll
                && ! in_array((string) $package, $ignore, true),
            ARRAY_FILTER_USE_KEY
        );

        static::ensureUniqueModuleNames($packages);

        return $packages;
    }

    /**
     * Ensure no two discovered packages define the same module name.
     *
     * @param array<string, array<string, mixed>> $packages
     */
    protected static function ensureUniqueModuleNames(array $packages): void
    {
        $modules = [];

        foreach ($packages as $packageName => $configuration) {
            $module = $configuration['module']['name'] ?? null;

            if ($module === null) {
                continue;
            }

            if (isset($modules[$module])) {
                throw new UnexpectedValueException(
                    "Packages [{$modules[$module]}] and [{$packageName}] both define the module [{$module}]. Module names must be unique. Remove one with [composer remove <package>] or exclude it via [extra.hypervel.dont-discover] and run [composer dump-autoload], since Artisan cannot start until the metadata is fixed."
                );
            }

            $modules[$module] = $packageName;
        }
    }

    /**
     * Get the module metadata from the Composer metadata of a module package.
     *
     * The checksum covers the autoloading, requirements and Hypervel metadata, so comparing
     * the checksum of an installed package with that of its current composer.json shows
     * whether the package has to be installed again. The version is left out because
     * Composer guesses one for a package that declares none.
     *
     * @param array<array-key, mixed> $package
     * @return array{name: string, install_path: null|string, namespaces: non-empty-array<string, list<string>>, requires: list<string>, dev_requires: list<string>, local: bool, checksum: string}
     */
    public static function moduleMetadata(array $package): array
    {
        $namespaces = array_map(
            fn (array|string $paths): array => array_values((array) $paths),
            $package['autoload']['psr-4'] ?? []
        );

        if ($namespaces === []) {
            throw new UnexpectedValueException(
                "Module package [{$package['name']}] must map a PSR-4 namespace in its composer.json [autoload] section. Update its composer.json and run [composer require {$package['name']}:*], since Artisan cannot start until Composer has the updated metadata."
            );
        }

        // Composer lowercases and sorts requirement names when it installs a package.
        $requires = array_change_key_case($package['require'] ?? []);
        $devRequires = array_change_key_case($package['require-dev'] ?? []);

        ksort($requires);
        ksort($devRequires);

        return [
            'name' => basename($package['name']),
            'install_path' => $package['install-path'] ?? null,
            'namespaces' => $namespaces,
            'requires' => array_keys($requires),
            'dev_requires' => array_keys($devRequires),
            'local' => ($package['dist']['type'] ?? null) === 'path',
            'checksum' => hash('xxh128', serialize([
                $package['autoload'] ?? [],
                $requires,
                $devRequires,
                $package['extra']['hypervel'] ?? [],
            ])),
        ];
    }

    /**
     * Build the manifest and write it to disk.
     *
     * @return array<string, array<string, mixed>>
     */
    public function build(): array
    {
        $manifest = $this->prepareManifest(static::discoverInstalledPackages(
            $this->files,
            $this->vendorPath,
            $this->discoverRootPackage ? [] : $this->packagesToIgnore(),
            $this->discoverRootPackage ? $this->basePath : null,
        ));

        $this->write($manifest);

        $this->rawManifest = $manifest;

        return $manifest;
    }

    /**
     * Prepare a built or cached manifest before it is stored or used.
     *
     * @param array<string, array<string, mixed>> $manifest
     * @return array<string, array<string, mixed>>
     */
    protected function prepareManifest(array $manifest): array
    {
        return $manifest;
    }

    /**
     * Format the given package name.
     */
    protected function format(string $package): string
    {
        return static::formatPackageName($package, $this->vendorPath);
    }

    /**
     * Format the given package name with the given vendor path.
     */
    protected static function formatPackageName(string $package, string $vendorPath): string
    {
        return str_replace($vendorPath . '/', '', $package);
    }

    /**
     * Get the formatted package name from Composer metadata.
     *
     * @param array<array-key, mixed> $package
     */
    protected static function packageName(array $package, string $location, string $vendorPath): string
    {
        $name = $package['name'] ?? null;

        if (! is_string($name) || $name === '') {
            throw new UnexpectedValueException(
                "Composer metadata {$location} member [name] must be a non-empty string."
            );
        }

        $formatted = static::formatPackageName($name, $vendorPath);

        if ($formatted === '') {
            throw new UnexpectedValueException("Composer metadata {$location} has an empty formatted package name.");
        }

        return $formatted;
    }

    /**
     * Get the Hypervel configuration from Composer metadata.
     *
     * @param array<array-key, mixed> $package
     * @return array<string, mixed>
     */
    protected static function hypervelExtra(array $package, string $location): array
    {
        $extra = $package['extra'] ?? null;

        if (! is_array($extra) || ! array_key_exists('hypervel', $extra)) {
            return [];
        }

        if (! is_array($extra['hypervel'])) {
            throw new UnexpectedValueException(
                "Composer metadata {$location} member [extra.hypervel] must contain an array."
            );
        }

        return $extra['hypervel'];
    }

    /**
     * Get the package names ignored by root composer metadata.
     *
     * @return array<int, string>
     */
    public static function packagesToIgnoreFromComposer(Filesystem $files, string $basePath): array
    {
        $ignore = static::rootHypervelExtra($files, $basePath, 'dont-discover');

        return is_array($ignore) ? $ignore : [];
    }

    /**
     * Get a root Composer extra.hypervel value.
     */
    public static function rootHypervelExtra(Filesystem $files, string $basePath, string $key): mixed
    {
        $hypervel = static::hypervelExtra(self::rootComposer($files, $basePath), "root package in [{$basePath}/composer.json]");

        return $hypervel[$key] ?? null;
    }

    /** @return array<array-key, mixed> */
    private static function rootComposer(Filesystem $files, string $basePath): array
    {
        $path = $basePath . '/composer.json';

        if (! $files->isFile($path)) {
            return [];
        }

        $composer = Json::decode($files->get($path));

        if (! is_array($composer)) {
            throw new UnexpectedValueException("Composer metadata [{$path}] must contain an array.");
        }

        return $composer;
    }

    /**
     * Get the package names that should be ignored during build.
     *
     * Only includes project-level dont-discover from composer.json.
     * Runtime ignores (from ignorePackageDiscoveriesFrom) are applied
     * at read time in getManifest(), not at build time.
     *
     * @return array<int, string>
     */
    protected function packagesToIgnore(): array
    {
        return static::packagesToIgnoreFromComposer($this->files, $this->basePath);
    }

    /**
     * Exclude packages for this application before provider registration.
     *
     * @param array<int, string> $packages
     */
    #[BootOrTestsOnly]
    public function ignorePackageDiscoveriesFrom(array $packages): void
    {
        $this->ignoredPackages = array_fill_keys($packages, true);
    }

    /**
     * Write the given manifest array to disk.
     *
     * @param array<string, array<string, mixed>> $manifest
     *
     * @throws Exception
     */
    protected function write(array $manifest): void
    {
        if (! is_writable($dirname = dirname($this->manifestPath))) {
            throw new Exception("The {$dirname} directory must be present and writable.");
        }

        $this->files->replace(
            $this->manifestPath,
            '<?php return ' . var_export($manifest, true) . ';'
        );
    }
}
