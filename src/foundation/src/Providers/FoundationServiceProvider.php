<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Providers;

use Carbon\FactoryImmutable;
use Hypervel\Concurrency\Console\InvokeSerializedClosureCommand;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Container\Container as BaseContainer;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Console\Kernel as ConsoleKernelContract;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Foundation\ExceptionRenderer;
use Hypervel\Contracts\Foundation\MaintenanceMode as MaintenanceModeContract;
use Hypervel\Contracts\View\Factory as ViewFactory;
use Hypervel\Core\Events\BeforeWorkerStart;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Grammar;
use Hypervel\Foundation\Console\AboutCommand;
use Hypervel\Foundation\Console\ApiInstallCommand;
use Hypervel\Foundation\Console\BroadcastingInstallCommand;
use Hypervel\Foundation\Console\CastMakeCommand;
use Hypervel\Foundation\Console\ChannelListCommand;
use Hypervel\Foundation\Console\ChannelMakeCommand;
use Hypervel\Foundation\Console\ClassMakeCommand;
use Hypervel\Foundation\Console\ClearCompiledCommand;
use Hypervel\Foundation\Console\CliDumper;
use Hypervel\Foundation\Console\ComponentMakeCommand;
use Hypervel\Foundation\Console\ConfigCacheCommand;
use Hypervel\Foundation\Console\ConfigClearCommand;
use Hypervel\Foundation\Console\ConfigMakeCommand;
use Hypervel\Foundation\Console\ConfigPublishCommand;
use Hypervel\Foundation\Console\ConfigShowCommand;
use Hypervel\Foundation\Console\ConsoleMakeCommand;
use Hypervel\Foundation\Console\DevCommand;
use Hypervel\Foundation\Console\DevListCommand;
use Hypervel\Foundation\Console\DownCommand;
use Hypervel\Foundation\Console\EnumMakeCommand;
use Hypervel\Foundation\Console\EnvironmentCommand;
use Hypervel\Foundation\Console\EnvironmentDecryptCommand;
use Hypervel\Foundation\Console\EnvironmentEncryptCommand;
use Hypervel\Foundation\Console\EventCacheCommand;
use Hypervel\Foundation\Console\EventClearCommand;
use Hypervel\Foundation\Console\EventListCommand;
use Hypervel\Foundation\Console\EventMakeCommand;
use Hypervel\Foundation\Console\ExceptionMakeCommand;
use Hypervel\Foundation\Console\InterfaceMakeCommand;
use Hypervel\Foundation\Console\JobMakeCommand;
use Hypervel\Foundation\Console\JobMiddlewareMakeCommand;
use Hypervel\Foundation\Console\LangPublishCommand;
use Hypervel\Foundation\Console\ListenerMakeCommand;
use Hypervel\Foundation\Console\MailMakeCommand;
use Hypervel\Foundation\Console\ModelMakeCommand;
use Hypervel\Foundation\Console\ModuleListCommand;
use Hypervel\Foundation\Console\ModuleMakeCommand;
use Hypervel\Foundation\Console\ModuleRemoveCommand;
use Hypervel\Foundation\Console\ModuleSyncCommand;
use Hypervel\Foundation\Console\NotificationMakeCommand;
use Hypervel\Foundation\Console\ObserverMakeCommand;
use Hypervel\Foundation\Console\OptimizeClearCommand;
use Hypervel\Foundation\Console\OptimizeCommand;
use Hypervel\Foundation\Console\PackageDiscoverCommand;
use Hypervel\Foundation\Console\PolicyMakeCommand;
use Hypervel\Foundation\Console\ProviderMakeCommand;
use Hypervel\Foundation\Console\ReloadCommand;
use Hypervel\Foundation\Console\RequestMakeCommand;
use Hypervel\Foundation\Console\ResourceMakeCommand;
use Hypervel\Foundation\Console\RouteCacheCommand;
use Hypervel\Foundation\Console\RouteClearCommand;
use Hypervel\Foundation\Console\RouteListCommand;
use Hypervel\Foundation\Console\RuleMakeCommand;
use Hypervel\Foundation\Console\ScopeMakeCommand;
use Hypervel\Foundation\Console\StorageLinkCommand;
use Hypervel\Foundation\Console\StorageUnlinkCommand;
use Hypervel\Foundation\Console\StubPublishCommand;
use Hypervel\Foundation\Console\TestMakeCommand;
use Hypervel\Foundation\Console\TraitMakeCommand;
use Hypervel\Foundation\Console\UpCommand;
use Hypervel\Foundation\Console\VendorPublishCommand;
use Hypervel\Foundation\Console\ViewCacheCommand;
use Hypervel\Foundation\Console\ViewClearCommand;
use Hypervel\Foundation\Console\ViewMakeCommand;
use Hypervel\Foundation\DevCommands;
use Hypervel\Foundation\Exceptions\Renderer\Listener;
use Hypervel\Foundation\Exceptions\Renderer\Mappers\BladeMapper;
use Hypervel\Foundation\Exceptions\Renderer\Renderer;
use Hypervel\Foundation\Http\HtmlDumper;
use Hypervel\Foundation\MaintenanceModeManager;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Foundation\Precognition;
use Hypervel\Foundation\Validation\InputFileCollisions;
use Hypervel\Foundation\WorkerCachedMaintenanceMode;
use Hypervel\Http\Request;
use Hypervel\Log\Events\MessageLogged;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Jobs\SyncJob;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Composer;
use Hypervel\Support\DateFactory;
use Hypervel\Support\Defer\DeferredCallback;
use Hypervel\Support\Defer\DeferredCallbackCollection;
use Hypervel\Support\Facades\URL;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\Redactor;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Uri;
use Hypervel\Testing\LoggedExceptionCollection;
use Hypervel\Validation\ValidationException;
use Psr\Clock\ClockInterface;
use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;
use Symfony\Component\VarDumper\Caster\StubCaster;
use Symfony\Component\VarDumper\Cloner\AbstractCloner;

use function array_key_exists;
use function array_keys;
use function class_exists;
use function date_default_timezone_set;
use function in_array;
use function mb_internal_encoding;
use function parse_url;

class FoundationServiceProvider extends ServiceProvider
{
    protected Repository $config;

    public function __construct(protected ApplicationContract $app)
    {
        $this->config = $app->make('config');
    }

    public function boot(): void
    {
        $this->setDefaultTimezone();
        $this->setInternalEncoding();
        DevCommands::registerDefaults();

        $events = $this->app->make('events');

        $events->listen(BeforeWorkerStart::class, static function (): void {
            // A provider may have read maintenance state before the server forked.
            WorkerCachedMaintenanceMode::flushCache();
        });

        if ($this->app->hasDebugModeEnabled() && ! $this->app->has(ExceptionRenderer::class)) {
            $this->app->make(Listener::class)->registerListeners(
                $this->app->make(Dispatcher::class)
            );
        }

        if ($this->app->runningInConsole()) {
            $this->app->make(ProviderRegistrations::class)->registerStubDirectory(__DIR__ . '/../Console/stubs');

            $this->publishes([
                __DIR__ . '/../Exceptions/views' => $this->app->resourcePath('views/errors/'),
            ], 'hypervel-errors');
        }
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->instance(Redactor::class, new Redactor($this->config->array('app.sensitive_fields')));

        $this->app->singleton('composer', fn ($app) => new Composer(
            $app->make('files'),
            $app->projectPath()
        ));

        $this->app->singletonIf('date', DateFactory::class);

        $this->registerDeferHandler();
        $this->registerClock();
        $this->registerConsoleSchedule();
        $this->registerMaintenanceModeManager();
        $this->registerRequestValidation();
        $this->registerRequestSignatureValidation();
        $this->registerUriUrlGeneration();

        $this->registerDumper();
        $this->registerExceptionTracking();
        $this->registerExceptionRenderer();

        $this->commands([
            AboutCommand::class,
            ApiInstallCommand::class,
            BroadcastingInstallCommand::class,
            CastMakeCommand::class,
            ChannelListCommand::class,
            ChannelMakeCommand::class,
            ClearCompiledCommand::class,
            ClassMakeCommand::class,
            ComponentMakeCommand::class,
            ConfigCacheCommand::class,
            ConfigClearCommand::class,
            ConfigMakeCommand::class,
            ConfigPublishCommand::class,
            ConfigShowCommand::class,
            ConsoleMakeCommand::class,
            DevCommand::class,
            DevListCommand::class,
            DownCommand::class,
            EnvironmentCommand::class,
            EnvironmentDecryptCommand::class,
            EnvironmentEncryptCommand::class,
            EnumMakeCommand::class,
            EventCacheCommand::class,
            EventClearCommand::class,
            EventListCommand::class,
            EventMakeCommand::class,
            ExceptionMakeCommand::class,
            InterfaceMakeCommand::class,
            InvokeSerializedClosureCommand::class,
            JobMakeCommand::class,
            JobMiddlewareMakeCommand::class,
            LangPublishCommand::class,
            ListenerMakeCommand::class,
            MailMakeCommand::class,
            ModelMakeCommand::class,
            ModuleListCommand::class,
            ModuleMakeCommand::class,
            ModuleRemoveCommand::class,
            ModuleSyncCommand::class,
            NotificationMakeCommand::class,
            ObserverMakeCommand::class,
            OptimizeCommand::class,
            OptimizeClearCommand::class,
            PackageDiscoverCommand::class,
            PolicyMakeCommand::class,
            ProviderMakeCommand::class,
            ReloadCommand::class,
            RequestMakeCommand::class,
            ResourceMakeCommand::class,
            RouteCacheCommand::class,
            RouteClearCommand::class,
            RouteListCommand::class,
            RuleMakeCommand::class,
            ScopeMakeCommand::class,
            StorageLinkCommand::class,
            StorageUnlinkCommand::class,
            StubPublishCommand::class,
            TestMakeCommand::class,
            TraitMakeCommand::class,
            UpCommand::class,
            VendorPublishCommand::class,
            ViewCacheCommand::class,
            ViewClearCommand::class,
            ViewMakeCommand::class,
        ]);
    }

    /**
     * Register the framework clock implementation.
     */
    protected function registerClock(): void
    {
        $this->app->singleton(
            ClockInterface::class,
            fn () => new FactoryImmutable(className: CarbonImmutable::class)
        );
    }

    /**
     * Register the console schedule implementation.
     *
     * The schedule binding is shared for the worker lifetime, and calling
     * this again replaces the schedule used by later resolutions.
     */
    #[BootOnly]
    public function registerConsoleSchedule(): void
    {
        $this->app->singleton(Schedule::class, function ($app) {
            return $app->make(ConsoleKernelContract::class)->resolveConsoleSchedule();
        });
    }

    /**
     * Register a var dumper (with source) to debug variables.
     *
     * The dumper handler and casters are process-global and apply to every
     * later dump in the worker.
     */
    #[BootOnly]
    public function registerDumper(): void
    {
        AbstractCloner::$defaultCasters[ConnectionInterface::class] ??= [StubCaster::class, 'cutInternals'];
        AbstractCloner::$defaultCasters[Container::class] ??= [StubCaster::class, 'cutInternals'];
        AbstractCloner::$defaultCasters[Dispatcher::class] ??= [StubCaster::class, 'cutInternals'];
        AbstractCloner::$defaultCasters[Grammar::class] ??= [StubCaster::class, 'cutInternals'];

        $basePath = $this->app->projectPath();

        $compiledViewPath = $this->config->string('view.compiled');

        $formatExists = array_key_exists('VAR_DUMPER_FORMAT', $_SERVER);
        $format = $_SERVER['VAR_DUMPER_FORMAT'] ?? null;

        // Symfony refuses to replace its handler while this variable is set.
        unset($_SERVER['VAR_DUMPER_FORMAT']);

        try {
            match (true) {
                $format === 'html' => HtmlDumper::register($basePath, $compiledViewPath),
                $format === 'cli' => CliDumper::register($basePath, $compiledViewPath),
                $format === 'server' => null,
                $format && parse_url($format, PHP_URL_SCHEME) === 'tcp' => null,
                default => in_array(PHP_SAPI, ['cli', 'phpdbg'], true)
                    ? CliDumper::register($basePath, $compiledViewPath)
                    : HtmlDumper::register($basePath, $compiledViewPath),
            };
        } finally {
            if ($formatExists) {
                $_SERVER['VAR_DUMPER_FORMAT'] = $format;
            }
        }
    }

    /**
     * Register the defer lifecycle handlers.
     */
    protected function registerDeferHandler(): void
    {
        $this->app->scoped(DeferredCallbackCollection::class);
        $events = $this->app->make('events');

        // Deferred jobs use coroutine-exit callbacks, not this collection, so their
        // JobAttempted events can drain it without recursively running the same job.
        // A canceled attempt skips deferred work, as every other canceled boundary does.
        $events->listen(function (JobAttempted $event) {
            if (($event->job instanceof SyncJob && $event->job->runsInline)
                || $event->canceled
                || ! BaseContainer::getInstance()->resolvedScoped(DeferredCallbackCollection::class)
            ) {
                return;
            }

            $this->app->make(DeferredCallbackCollection::class)
                ->invokeWhen(fn (DeferredCallback $callback) => $event->successful() || $callback->always);
        });
    }

    /**
     * Register the "validate" macro on the request.
     *
     * Request macros are static and shared by every request in the worker.
     *
     * @throws ValidationException
     */
    #[BootOnly]
    public function registerRequestValidation(): void
    {
        Request::macro('validate', function (array $rules, ...$params) {
            return tap(validator($this->all(), $rules, ...$params), function ($validator) {
                InputFileCollisions::reject($validator, $this);

                if ($this->isPrecognitive()) {
                    $validator->after(Precognition::afterValidationHook($this))
                        ->retainRules(array_keys(
                            $this->filterPrecognitiveRules($validator->getRulesWithoutPlaceholders())
                        ));
                }
            })->validate();
        });

        Request::macro('validateWithBag', function (string $errorBag, array $rules, ...$params) {
            try {
                return $this->validate($rules, ...$params);
            } catch (ValidationException $e) {
                $e->errorBag = $errorBag;

                throw $e;
            }
        });
    }

    /**
     * Register the "hasValidSignature" macro on the request.
     *
     * Request macros are static and shared by every request in the worker.
     */
    #[BootOnly]
    public function registerRequestSignatureValidation(): void
    {
        Request::macro('hasValidSignature', function ($absolute = true) {
            return URL::hasValidSignature($this, $absolute);
        });

        Request::macro('hasValidRelativeSignature', function () {
            return URL::hasValidSignature($this, $absolute = false);
        });

        Request::macro('hasValidSignatureWhileIgnoring', function ($ignoreQuery = [], $absolute = true) {
            return URL::hasValidSignature($this, $absolute, $ignoreQuery);
        });

        Request::macro('hasValidRelativeSignatureWhileIgnoring', function ($ignoreQuery = []) {
            return URL::hasValidSignature($this, $absolute = false, $ignoreQuery);
        });
    }

    /**
     * Register the maintenance mode manager and its caching decorator.
     *
     * The maintenance mode binding is shared for the worker lifetime, and
     * calling this again replaces the instance used by later resolutions.
     */
    #[BootOnly]
    public function registerMaintenanceModeManager(): void
    {
        $this->app->singleton(
            MaintenanceModeContract::class,
            fn () => new WorkerCachedMaintenanceMode(
                $this->app->make(MaintenanceModeManager::class)->driver(),
                $this->app->make('config')->integer('app.maintenance.refresh_interval')
            )
        );
    }

    /**
     * Register the exception tracking for tests.
     */
    protected function registerExceptionTracking(): void
    {
        // Applications can use the testing environment without installing hypervel/testing.
        if (! $this->app->runningUnitTests() || ! class_exists(LoggedExceptionCollection::class)) {
            return;
        }

        $this->app->instance(
            LoggedExceptionCollection::class,
            new LoggedExceptionCollection
        );

        $this->app->make('events')->listen(MessageLogged::class, function ($event) {
            if (isset($event->context['exception'])) {
                $this->app->make(LoggedExceptionCollection::class)
                    ->push($event->context['exception']);
            }
        });
    }

    /**
     * Register the exception renderer.
     */
    protected function registerExceptionRenderer(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../Exceptions/views', 'hypervel-exceptions');

        if (! $this->app->hasDebugModeEnabled()) {
            return;
        }

        $this->loadViewsFrom(
            __DIR__ . '/../../resources/exceptions/renderer',
            'hypervel-exceptions-renderer'
        );

        $this->app->singleton(Renderer::class, function () {
            $errorRenderer = new HtmlErrorRenderer(
                $this->config->boolean('app.debug'),
            );

            return new Renderer(
                $this->app->make(ViewFactory::class),
                $this->app->make(Listener::class),
                $errorRenderer,
                $this->app->make(BladeMapper::class),
                $this->app->projectPath(),
                $this->app->make(PackageManifest::class)->resolvedVendorPath(),
                $this->app->make(Redactor::class),
            );
        });

        $this->app->singleton(Listener::class);
    }

    protected function registerUriUrlGeneration(): void
    {
        Uri::setUrlGeneratorResolver(
            fn () => app('url')
        );
    }

    /**
     * Set the default timezone from the application configuration.
     */
    protected function setDefaultTimezone(): void
    {
        date_default_timezone_set($this->config->string('app.timezone'));
    }

    /**
     * Set the internal character encoding.
     */
    protected function setInternalEncoding(): void
    {
        mb_internal_encoding('UTF-8');
    }
}
