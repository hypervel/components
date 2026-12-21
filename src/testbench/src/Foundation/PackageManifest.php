<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest as FoundationPackageManifest;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\Module;
use Hypervel\Testbench\Bootstrapper;
use Override;
use UnexpectedValueException;

use function array_diff_key;
use function array_filter;
use function array_key_exists;
use function array_merge;
use function array_unique;
use function array_values;
use function class_exists;
use function dirname;
use function Hypervel\Testbench\is_testbench_cli;
use function Hypervel\Testbench\package_path;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function method_exists;

/**
 * @api
 */
class PackageManifest extends FoundationPackageManifest
{
    /**
     * The current testbench instance.
     */
    protected ?object $testbench = null;

    /**
     * Packages that must remain discoverable when discovery is disabled.
     *
     * @var array<int, string>
     */
    protected array $requiredPackages = [];

    /**
     * The package's own manifest entry, keyed by its package name.
     *
     * @var null|array<string, array<string, mixed>>
     */
    protected ?array $rootManifest = null;

    /**
     * Create a new package manifest instance.
     */
    public function __construct(
        Filesystem $files,
        string $basePath,
        ?string $manifestPath,
        ?object $testbench = null
    ) {
        parent::__construct($files, $basePath, $manifestPath);

        // The base path is a disposable copy or a configured skeleton whose vendor link
        // already points at the package's install. Resolving COMPOSER_VENDOR_DIR
        // against the copy would miss it.
        $this->vendorPath = $basePath . '/vendor';

        $this->setTestbench($testbench);
    }

    /**
     * Swap the application binding to the Testbench package manifest.
     */
    public static function swap(ApplicationContract $app, ?object $testbench = null): void
    {
        FoundationPackageManifest::ignorePackageDiscoveriesFrom([]);

        // Built on first use because the swap runs before environment variables load,
        // and APP_PACKAGES_CACHE may come from .env, Testbench env values or #[WithEnv].
        $app->singleton(FoundationPackageManifest::class, static fn (ApplicationContract $app): static => new static(
            new Filesystem,
            $app->basePath(),
            $app->getCachedPackagesPath(),
            $testbench
        ));

        $app->alias(FoundationPackageManifest::class, self::class);
    }

    /**
     * Set the current testbench instance.
     */
    public function setTestbench(?object $testbench): void
    {
        $this->testbench = $testbench;
    }

    /**
     * Require packages even when discovery is disabled.
     *
     * @return $this
     */
    public function requires(string ...$packages): static
    {
        $this->requiredPackages = array_values(array_unique(
            array_merge($this->requiredPackages, Arr::wrap($packages))
        ));

        return $this;
    }

    /**
     * Get the manifest path.
     */
    public function getManifestPath(): ?string
    {
        return $this->manifestPath;
    }

    /**
     * Determine if the manifest includes the package's own Composer metadata.
     */
    public function discoversRootPackage(): bool
    {
        return static::discoversRootPackageAt(
            $this->basePath,
            $this->testbench !== null
                && method_exists($this->testbench, 'discoversRootPackage')
                && $this->testbench->discoversRootPackage() === true,
        );
    }

    /**
     * Determine if a manifest for the given base path includes the package's own Composer metadata.
     *
     * Remote commands can start before an application exists, so the decision is also
     * available without a manifest instance.
     */
    public static function discoversRootPackageAt(string $basePath, bool $optedIn = false): bool
    {
        // A child sharing its parent's runtime follows the parent's decision, so its own
        // CLI identity cannot change the manifest the parent and its subprocesses read.
        if (Bootstrapper::isRuntimeCopy($basePath) && ! Bootstrapper::ownsRuntimePath($basePath)) {
            // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the parent process passes its decision to child processes through the environment)
            return Env::get('TESTBENCH_DISCOVERS_ROOT_PACKAGE') === true;
        }

        // PHPUnit workers are not Testbench CLI processes, but package:test workers
        // still need the package root metadata.
        return is_testbench_cli() || Env::has('TESTBENCH_PACKAGE_TESTER') || $optedIn;
    }

    /**
     * Get the current package manifest.
     */
    #[Override]
    protected function getManifest(): array
    {
        $ignore = $this->testbench !== null && method_exists($this->testbench, 'ignorePackageDiscoveriesFrom')
            ? ($this->testbench->ignorePackageDiscoveriesFrom() ?? [])
            : [];

        $ignoreAll = in_array('*', $ignore, true);
        $requiredPackages = $this->requiredPackages;

        return (new Collection(parent::getManifest()))
            ->reject(static fn (array $configuration, string $package): bool => ($ignoreAll && ! in_array($package, $requiredPackages, true)) || in_array($package, $ignore, true))
            ->map(static function (array $configuration): ?array {
                foreach ($configuration['providers'] ?? [] as $provider) {
                    if (! class_exists($provider)) {
                        return null;
                    }
                }

                return $configuration;
            })
            ->filter()
            ->all();
    }

    /**
     * Get the packages that should be ignored during manifest build.
     *
     * @return array<int, string>
     */
    #[Override]
    protected function packagesToIgnore(): array
    {
        return [];
    }

    /**
     * Get the root package discovery configuration.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function providersFromRoot(): array
    {
        if ($this->rootManifest !== null) {
            return $this->rootManifest;
        }

        $package = $this->providersFromTestbench();

        if ($package === null) {
            return $this->rootManifest = [];
        }

        $composerFile = package_path('composer.json');
        $location = "root package in [{$composerFile}]";
        $extra = static::hypervelExtra($package, $location);
        $isModule = ($package['type'] ?? null) === Module::PACKAGE_TYPE;

        // Composer only requires names for published packages. An unnamed root has no
        // manifest entry to replace, so it needs a name only when its metadata is discovered.
        if (! array_key_exists('name', $package) && (($extra === [] && ! $isModule) || ! $this->discoversRootPackage())) {
            return $this->rootManifest = [];
        }

        $name = static::packageName($package, $location, $this->vendorPath);

        if ($isModule) {
            if (is_string($package['version'] ?? null)) {
                $extra['version'] = $package['version'];
            }

            $extra['module'] = static::moduleMetadata([
                ...$package,
                'name' => $name,
                'install-path' => dirname($composerFile),
                'dist' => ['type' => 'path'],
            ]);
        } else {
            unset($extra['module']);
        }

        return $this->rootManifest = [
            $name => $extra,
        ];
    }

    /**
     * Get the root package composer metadata.
     *
     * @return null|array<string, mixed>
     */
    protected function providersFromTestbench(): ?array
    {
        if (is_file($composerFile = package_path('composer.json'))) {
            $package = $this->files->json($composerFile, JSON_THROW_ON_ERROR);

            if (! is_array($package)) {
                throw new UnexpectedValueException("Composer metadata [{$composerFile}] must contain an array.");
            }

            return $package;
        }

        return null;
    }

    /**
     * Prepare a built or cached manifest before it is stored or used.
     */
    #[Override]
    protected function prepareManifest(array $manifest): array
    {
        $root = $this->providersFromRoot();

        // Replace any cached root entry, so the manifest follows the current discovery
        // decision rather than whichever process last wrote the file.
        $manifest = array_diff_key($manifest, $root);

        if (! $this->discoversRootPackage()) {
            return $manifest;
        }

        $manifest = array_merge($manifest, array_filter($root));

        static::ensureUniqueModuleNames($manifest);

        return $manifest;
    }
}
