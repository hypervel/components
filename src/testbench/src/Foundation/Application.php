<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation;

use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Bootstrap\LoadEnvironmentVariables;
use Hypervel\Support\Arr;
use Hypervel\Support\UndefinedValue;
use Hypervel\Testbench\Concerns\CreatesApplication;
use Hypervel\Testbench\Contracts\Config as ConfigContract;
use Hypervel\Testbench\Foundation\Bootstrap\EnsuresDefaultConfiguration;
use Hypervel\Testbench\Foundation\Bootstrap\LoadEnvironmentVariablesFromArray;
use Throwable;

use function array_keys;
use function array_merge;
use function array_replace;
use function call_user_func;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function getenv;
use function is_bool;
use function is_callable;
use function is_file;
use function is_string;
use function putenv;
use function str_starts_with;

/**
 * @api
 *
 * @phpstan-import-type TOptionalExtraConfig from Config
 *
 * @phpstan-type TConfig array{
 *   extra?: TOptionalExtraConfig,
 *   load_environment_variables?: bool,
 *   enables_package_discoveries?: bool,
 *   discovers_root_package?: bool
 * }
 */
class Application
{
    use CreatesApplication {
        createApplication as protected createApplicationFromTrait;
        resolveApplicationResolvingCallback as protected resolveApplicationResolvingCallbackFromTrait;
        resolveApplicationConfiguration as protected resolveApplicationConfigurationFromTrait;
        resolveApplicationConsoleKernel as protected resolveApplicationConsoleKernelFromTrait;
        resolveApplicationHttpKernel as protected resolveApplicationHttpKernelFromTrait;
    }

    /**
     * The Hypervel application instance.
     */
    protected ApplicationContract $app;

    /**
     * List of configurations.
     *
     * @var array{
     *   env: array<int, string>,
     *   providers: array<int, class-string>,
     *   dont-discover: array<int, string>,
     *   bootstrappers: null|array<int, class-string>|class-string
     * }
     */
    protected array $config = [
        'env' => [],
        'providers' => [],
        'dont-discover' => [],
        'bootstrappers' => [],
    ];

    /**
     * The application resolving callback.
     *
     * @var null|callable(ApplicationContract):void
     */
    protected $resolvingCallback;

    /**
     * Load environment variables from disk.
     */
    protected bool $loadEnvironmentVariables = false;

    /**
     * Discover the package's own Composer metadata outside the Testbench CLI.
     */
    protected bool $discoversRootPackage = false;

    /**
     * Create a new application resolver.
     *
     * @param null|callable(ApplicationContract):void $resolvingCallback
     */
    public function __construct(
        protected readonly ?string $basePath = null,
        ?callable $resolvingCallback = null
    ) {
        $this->resolvingCallback = $resolvingCallback;
    }

    /**
     * Create a new application resolver.
     *
     * @param null|callable(ApplicationContract):void $resolvingCallback
     * @param TConfig $options
     */
    public static function make(?string $basePath = null, ?callable $resolvingCallback = null, array $options = []): static
    {
        return (new static($basePath, $resolvingCallback))->configure($options);
    }

    /**
     * Create a new application resolver from configuration.
     *
     * @param null|callable(ApplicationContract):void $resolvingCallback
     * @param TConfig $options
     */
    public static function makeFromConfig(ConfigContract $config, ?callable $resolvingCallback = null, array $options = []): static
    {
        $basePath = $config['hypervel'] ?? static::applicationBasePath();

        return (new static($basePath, $resolvingCallback))->configure(array_merge($options, [
            'load_environment_variables' => is_file("{$basePath}/.env"),
            'extra' => $config->getExtraAttributes(),
        ]));
    }

    /**
     * Create a new application instance.
     *
     * @param null|callable(ApplicationContract):void $resolvingCallback
     * @param TConfig $options
     */
    public static function create(?string $basePath = null, ?callable $resolvingCallback = null, array $options = []): ApplicationContract
    {
        return static::make($basePath, $resolvingCallback, $options)->createApplication();
    }

    /**
     * Create a new application instance from configuration.
     *
     * @param null|callable(ApplicationContract):void $resolvingCallback
     * @param TConfig $options
     */
    public static function createFromConfig(ConfigContract $config, ?callable $resolvingCallback = null, array $options = []): ApplicationContract
    {
        return static::makeFromConfig($config, $resolvingCallback, $options)->createApplication();
    }

    /**
     * Create symlink to vendor path via new application instance.
     */
    public static function createVendorSymlink(?string $basePath, string $workingVendorPath): ApplicationContract
    {
        $originalTimezone = date_default_timezone_get();
        $app = static::create(basePath: $basePath, options: ['extra' => ['dont-discover' => ['*']]]);

        try {
            (new Actions\CreateVendorSymlink($workingVendorPath))->handle($app);
        } catch (Throwable $exception) {
            static::terminateAndFlushApplication($app);
            date_default_timezone_set($originalTimezone);

            throw $exception;
        }

        return $app;
    }

    /**
     * Delete symlink to vendor path via new application instance.
     */
    public static function deleteVendorSymlink(?string $basePath): ApplicationContract
    {
        $originalTimezone = date_default_timezone_get();
        $app = static::create(basePath: $basePath, options: ['extra' => ['dont-discover' => ['*']]]);

        try {
            (new Actions\DeleteVendorSymlink)->handle($app);
        } catch (Throwable $exception) {
            static::terminateAndFlushApplication($app);
            date_default_timezone_set($originalTimezone);

            throw $exception;
        }

        return $app;
    }

    /**
     * Configure the application options.
     *
     * @param TConfig $options
     * @return $this
     */
    public function configure(array $options): static
    {
        if (isset($options['load_environment_variables']) && is_bool($options['load_environment_variables'])) {
            $this->loadEnvironmentVariables = $options['load_environment_variables'];
        }

        if (isset($options['enables_package_discoveries']) && is_bool($options['enables_package_discoveries'])) {
            $options['extra']['dont-discover'] = $options['enables_package_discoveries'] ? [] : ['*'];
        }

        if (isset($options['discovers_root_package']) && is_bool($options['discovers_root_package'])) {
            $this->discoversRootPackage = $options['discovers_root_package'];
        }

        $config = Arr::only($options['extra'] ?? [], array_keys($this->config));

        /** @var array{
         *   env?: array<int, string>,
         *   providers?: array<int, class-string>,
         *   dont-discover?: array<int, string>,
         *   bootstrappers?: null|array<int, class-string>|class-string
         * } $config
         */
        $this->config = array_replace($this->config, $config);

        return $this;
    }

    /**
     * Determine if the container is running as a TestCase.
     */
    public function isRunningTestCase(): bool
    {
        return false;
    }

    /**
     * Ignore package discovery from.
     *
     * @api
     *
     * @return array<int, string>
     */
    public function ignorePackageDiscoveriesFrom(): array
    {
        return $this->config['dont-discover'];
    }

    /**
     * Determine if package discovery includes the package's own Composer metadata.
     */
    public function discoversRootPackage(): bool
    {
        return $this->discoversRootPackage;
    }

    /**
     * Create the application instance.
     */
    public function createApplication(): ApplicationContract
    {
        $restoreEnvironment = $this->maskInheritedStandaloneEnvironment();

        try {
            return $this->createApplicationFromTrait();
        } finally {
            $restoreEnvironment();
        }
    }

    /**
     * Mask inherited framework APP_ENV for standalone Testbench apps.
     *
     * The framework suite forces APP_ENV=testing globally via phpunit.xml.dist.
     * Standalone Testbench applications should instead use the workbench config
     * default unless the caller explicitly supplied APP_ENV or requested on-disk
     * environment loading.
     *
     * @return Closure(): void
     */
    protected function maskInheritedStandaloneEnvironment(): Closure
    {
        if (
            Env::has('TESTBENCH_PACKAGE_TESTER')
            || $this->hasConfiguredEnvironmentVariable('APP_ENV')
            || (Env::has('TESTBENCH_PACKAGE_REMOTE') && (isset($_SERVER['APP_ENV']) || isset($_ENV['APP_ENV'])))
        ) {
            return static fn (): null => null;
        }

        $originalServerValue = $_SERVER['APP_ENV'] ?? new UndefinedValue;
        $originalEnvironmentValue = $_ENV['APP_ENV'] ?? new UndefinedValue;
        $originalProcessValue = getenv('APP_ENV');

        unset($_SERVER['APP_ENV'], $_ENV['APP_ENV']);

        putenv('APP_ENV');

        return static function () use ($originalServerValue, $originalEnvironmentValue, $originalProcessValue): void {
            if ($originalServerValue instanceof UndefinedValue) {
                unset($_SERVER['APP_ENV']);
            } else {
                $_SERVER['APP_ENV'] = $originalServerValue;
            }

            if ($originalEnvironmentValue instanceof UndefinedValue) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $originalEnvironmentValue;
            }

            if ($originalProcessValue === false) {
                putenv('APP_ENV');
            } else {
                putenv("APP_ENV={$originalProcessValue}");
            }
        };
    }

    /**
     * Determine if an environment variable was provided via Testbench config.
     */
    protected function hasConfiguredEnvironmentVariable(string $key): bool
    {
        foreach ($this->config['env'] as $environmentVariable) {
            if (! is_string($environmentVariable)) {
                continue;
            }

            if (str_starts_with($environmentVariable, "{$key}=")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the package providers.
     *
     * @api
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return $this->config['providers'];
    }

    /**
     * Get the package bootstrappers.
     *
     * @api
     *
     * @return array<int, class-string>
     */
    protected function getPackageBootstrappers(ApplicationContract $app): array
    {
        $bootstrappers = $this->config['bootstrappers'] ?? null;

        if ($bootstrappers === null) {
            return [];
        }

        return Arr::wrap($bootstrappers);
    }

    /**
     * Resolve application resolving callback.
     *
     * @internal
     */
    protected function resolveApplicationResolvingCallback(ApplicationContract $app): void
    {
        $this->resolveApplicationResolvingCallbackFromTrait($app);

        if (is_callable($this->resolvingCallback)) {
            call_user_func($this->resolvingCallback, $app);
        }
    }

    /**
     * Resolve the application's base path.
     *
     * @api
     */
    protected function getApplicationBasePath(): string
    {
        return $this->basePath ?? static::applicationBasePath();
    }

    /**
     * Resolve application core environment variables implementation.
     *
     * @internal
     */
    protected function prepareApplicationEnvironment(ApplicationContract $app): void
    {
        Env::disablePutenv();

        $app->terminating(static function (): void {
            Env::enablePutenv();
        });

        $environment = new LoadEnvironmentVariablesFromArray($this->config['env']);
        if ($this->loadEnvironmentVariables) {
            $app->afterBootstrapping(LoadEnvironmentVariables::class, $environment->bootstrap(...));
        } else {
            $app->instance(LoadEnvironmentVariables::class, $environment);
        }
    }

    /**
     * Load configuration and register package providers.
     *
     * @internal
     */
    protected function resolveApplicationConfiguration(ApplicationContract $app): void
    {
        $this->resolveApplicationConfigurationFromTrait($app);
        (new EnsuresDefaultConfiguration)->bootstrap($app);
    }

    /**
     * Resolve application console kernel implementation.
     *
     * @api
     */
    protected function resolveApplicationConsoleKernel(ApplicationContract $app): void
    {
        if ($this->hasCustomApplicationKernels()) {
            return;
        }

        $this->resolveApplicationConsoleKernelFromTrait($app);
    }

    /**
     * Resolve application HTTP kernel implementation.
     *
     * @api
     */
    protected function resolveApplicationHttpKernel(ApplicationContract $app): void
    {
        if ($this->hasCustomApplicationKernels()) {
            return;
        }

        $this->resolveApplicationHttpKernelFromTrait($app);
    }
}
