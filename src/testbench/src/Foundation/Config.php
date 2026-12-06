<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation;

use Hypervel\Support\Arr;
use Hypervel\Support\Fluent;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Contracts\Config as ConfigContract;
use InvalidArgumentException;
use Symfony\Component\Yaml\Yaml;

use function array_is_list;
use function array_key_exists;
use function array_merge;
use function array_replace;
use function array_unique;
use function array_values;
use function Hypervel\Filesystem\join_paths;
use function Hypervel\Testbench\parse_environment_variables;
use function Hypervel\Testbench\transform_relative_path;
use function is_array;
use function is_file;
use function is_null;
use function iterator_to_array;
use function str_contains;

/**
 * @api
 *
 * @phpstan-type TExtraConfig array{
 *   env: array,
 *   providers: array<int, class-string>,
 *   dont-discover: array<int, string>,
 *   bootstrappers: array<int, class-string>|class-string|null
 * }
 * @phpstan-type TOptionalExtraConfig array{
 *   env?: array,
 *   providers?: array<int, class-string>,
 *   dont-discover?: array<int, string>,
 *   bootstrappers?: array<int, class-string>|class-string|null
 * }
 * @phpstan-type TPurgeConfig array{
 *   directories: array<int, string>,
 *   files: array<int, string>
 * }
 * @phpstan-type TOptionalPurgeConfig array{
 *   directories?: array<int, string>,
 *   files?: array<int, string>
 * }
 * @phpstan-type TWorkbenchConfig array{
 *   start: string,
 *   user: string|int|null,
 *   guard: string|null,
 *   install: bool,
 *   auth: bool,
 *   welcome: bool|null,
 *   health: bool|null,
 *   sync: array<int, array{from: string, to: string, reverse?: bool}>,
 *   discovers: TWorkbenchDiscoversConfig
 * }
 * @phpstan-type TOptionalWorkbenchConfig array{
 *   start?: string,
 *   user?: string|int|null,
 *   guard?: string|null,
 *   install?: bool,
 *   auth?: bool,
 *   welcome?: bool|null,
 *   health?: bool|null,
 *   sync?: array<int, array{from: string, to: string, reverse?: bool}>,
 *   discovers?: TWorkbenchOptionalDiscoversConfig
 * }
 * @phpstan-type TWorkbenchDiscoversConfig array{
 *   config: bool,
 *   factories: bool,
 *   web: bool,
 *   api: bool,
 *   commands: bool,
 *   components: bool,
 *   views: bool
 * }
 * @phpstan-type TWorkbenchOptionalDiscoversConfig array{
 *   config?: bool,
 *   factories?: bool,
 *   web?: bool,
 *   api?: bool,
 *   commands?: bool,
 *   components?: bool,
 *   views?: bool
 * }
 * @phpstan-type TConfig array{
 *   hypervel: string|null,
 *   env: array,
 *   providers: array<int, class-string>,
 *   dont-discover: array<int, string>,
 *   bootstrappers: array<int, class-string>|class-string|null,
 *   migrations: array<int, string>|bool|string,
 *   seeders: array<array-key, mixed>|bool|string,
 *   purge: TOptionalPurgeConfig,
 *   workbench: TOptionalWorkbenchConfig
 * }
 * @phpstan-type TOptionalConfig array{
 *   hypervel?: string|null,
 *   env?: array,
 *   providers?: array<int, class-string>,
 *   dont-discover?: array<int, string>,
 *   bootstrappers?: array<int, class-string>|class-string|null,
 *   migrations?: array<int, string>|bool|string,
 *   seeders?: array<array-key, mixed>|bool|string,
 *   purge?: TOptionalPurgeConfig|null,
 *   workbench?: TOptionalWorkbenchConfig|null
 * }
 */
class Config extends Fluent implements ConfigContract
{
    /**
     * All of the attributes set on the fluent instance.
     *
     * @var array<string, mixed>
     *
     * @phpstan-var TConfig
     */
    protected array $defaultAttributes = [
        'hypervel' => null,
        'env' => [],
        'providers' => [],
        'dont-discover' => [],
        'migrations' => [],
        'seeders' => false,
        'bootstrappers' => [],
        'purge' => [],
        'workbench' => [],
    ];

    /**
     * The Workbench default configuration.
     *
     * @var array<string, array<int, string>>
     *
     * @phpstan-var TPurgeConfig
     */
    protected array $purgeConfig = [
        'directories' => [],
        'files' => [],
    ];

    /**
     * The Workbench default configuration.
     *
     * @var array<string, mixed>
     *
     * @phpstan-var TWorkbenchConfig
     */
    protected array $workbenchConfig = [
        'start' => '/',
        'user' => null,
        'guard' => null,
        'install' => true,
        'auth' => false,
        'welcome' => null,
        'health' => null,
        'sync' => [],
        'discovers' => [
            'config' => false,
            'factories' => false,
            'web' => false,
            'api' => false,
            'commands' => false,
            'components' => false,
            'views' => false,
        ],
    ];

    /**
     * The Workbench discovers default configuration.
     *
     * @var array<string, mixed>
     *
     * @phpstan-var TWorkbenchDiscoversConfig
     */
    protected array $workbenchDiscoversConfig = [
        'config' => false,
        'factories' => false,
        'web' => false,
        'api' => false,
        'commands' => false,
        'components' => false,
        'views' => false,
    ];

    /**
     * The directory the configuration was loaded from.
     */
    protected ?string $configurationPath = null;

    /**
     * The cached configuration used during tests.
     *
     * @var null|static
     */
    protected static ?self $cachedConfiguration = null;

    /**
     * Construct a new Config instance.
     *
     * @phpstan-param TOptionalConfig $attributes
     */
    public function __construct(iterable $attributes = [])
    {
        parent::__construct(array_replace($this->defaultAttributes, is_array($attributes) ? $attributes : iterator_to_array($attributes)));
    }

    /**
     * Load configuration from Yaml file.
     *
     * @param array<string, mixed> $defaults
     */
    public static function loadFromYaml(string $workingPath, ?string $filename = 'testbench.yaml', array $defaults = []): static
    {
        $filename = $filename ?? 'testbench.yaml';
        $config = $defaults;

        $filename = (new LazyCollection(static function () use ($filename) {
            yield $filename;
            yield "{$filename}.example";
            yield "{$filename}.dist";
        }))->map(static function ($file) use ($workingPath) {
            return str_contains($file, DIRECTORY_SEPARATOR) ? $file : join_paths($workingPath, $file);
        })->filter(static fn ($file) => is_file($file))
            ->first();

        if (! is_null($filename)) {
            $parsed = Yaml::parseFile($filename);

            /**
             * @var array<string, mixed> $config
             *
             * @phpstan-var TOptionalConfig $config
             */
            if ($parsed === null) {
                $config = $defaults;
            } elseif (! is_array($parsed) || ($parsed !== [] && array_is_list($parsed))) {
                throw new InvalidArgumentException('The Testbench configuration root must be a mapping.');
            } else {
                $config = $parsed;
            }

            // "@testbench" means the default skeleton. Resolving it here would bootstrap
            // Testbench again while it is still loading this file.
            $config['hypervel'] = transform(
                Arr::get($config, 'hypervel'),
                static fn (?string $path): ?string => $path === '@testbench' ? null : transform_relative_path($path, $workingPath)
            );

            if (isset($config['env']) && is_array($config['env']) && Arr::isAssoc($config['env'])) {
                $config['env'] = parse_environment_variables($config['env']);
            }
        }

        // YAML sections containing only comments are null rather than empty collections.
        foreach (['env', 'providers', 'dont-discover', 'migrations', 'bootstrappers'] as $key) {
            $config[$key] ??= [];
        }

        foreach (['purge', 'workbench'] as $key) {
            $config[$key] ??= [];

            if (! is_array($config[$key])) {
                throw new InvalidArgumentException("The Testbench [{$key}] configuration must be a mapping.");
            }
        }

        if (array_key_exists('discovers', $config['workbench'])) {
            $config['workbench']['discovers'] ??= [];
        }

        $configuration = new static($config);
        $configuration->configurationPath = $workingPath;

        return $configuration;
    }

    /**
     * Load (and cache) configuration from Yaml file.
     *
     * @param array<string, mixed> $defaults
     */
    public static function cacheFromYaml(string $workingPath, ?string $filename = 'testbench.yaml', array $defaults = []): static
    {
        return static::$cachedConfiguration ??= static::loadFromYaml($workingPath, $filename, $defaults);
    }

    /**
     * Add additional service providers.
     *
     * @param array<int, class-string<ServiceProvider>> $providers
     * @return $this
     */
    public function addProviders(array $providers): static
    {
        $this->attributes['providers'] = array_values(array_unique(array_merge($this->attributes['providers'], $providers)));

        return $this;
    }

    /**
     * Get the directory the configuration was loaded from, or null when it was not loaded from one.
     */
    public function getConfigurationPath(): ?string
    {
        return $this->configurationPath;
    }

    /**
     * Get extra attributes.
     *
     * @return array<string, mixed>
     *
     * @phpstan-return TExtraConfig
     */
    public function getExtraAttributes(): array
    {
        $attributes = $this->getAttributes();

        return [
            'env' => Arr::get($attributes, 'env', []),
            'bootstrappers' => Arr::get($attributes, 'bootstrappers', []),
            'providers' => Arr::get($attributes, 'providers', []),
            'dont-discover' => Arr::get($attributes, 'dont-discover', []),
        ];
    }

    /**
     * Get purge attributes.
     *
     * @return array<string, mixed>
     *
     * @phpstan-return TPurgeConfig
     */
    public function getPurgeAttributes(): array
    {
        return array_merge(
            $this->purgeConfig,
            $this->attributes['purge'],
        );
    }

    /**
     * Get workbench attributes.
     *
     * @return array<string, mixed>
     *
     * @phpstan-return TWorkbenchConfig
     */
    public function getWorkbenchAttributes(): array
    {
        $attributes = $this->getAttributes();

        $config = array_merge(
            $this->workbenchConfig,
            $attributes['workbench'],
        );

        $config['discovers'] = array_merge(
            $this->workbenchDiscoversConfig,
            Arr::get($attributes, 'workbench.discovers', [])
        );

        /** @var TWorkbenchConfig $config */
        return $config;
    }

    /**
     * Get workbench discovers attributes.
     *
     * @return array<string, mixed>
     *
     * @phpstan-return TWorkbenchDiscoversConfig
     */
    public function getWorkbenchDiscoversAttributes(): array
    {
        return Arr::get($this->getWorkbenchAttributes(), 'discovers');
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$cachedConfiguration = null;
    }
}
