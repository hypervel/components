<?php

declare(strict_types=1);

namespace Hypervel\Doctor;

use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Doctor\Console\DiagnosticMakeCommand;
use Hypervel\Doctor\Console\DoctorCommand;
use Hypervel\Doctor\Diagnostics\ApplicationKeyIsSet;
use Hypervel\Doctor\Diagnostics\ApplicationTimezoneIsValid;
use Hypervel\Doctor\Diagnostics\ApplicationTrustedHostIsConfigured;
use Hypervel\Doctor\Diagnostics\BootstrapCacheMatchesEnvironment;
use Hypervel\Doctor\Diagnostics\CacheStoreIsReachable;
use Hypervel\Doctor\Diagnostics\ComposerAuditPasses;
use Hypervel\Doctor\Diagnostics\ComposerAutoloadIsAuthoritative;
use Hypervel\Doctor\Diagnostics\ComposerAutoloadIsValid;
use Hypervel\Doctor\Diagnostics\ComposerLockIsFresh;
use Hypervel\Doctor\Diagnostics\ConfigurationCanBeCached;
use Hypervel\Doctor\Diagnostics\ConfigurationFilesCanBeLoaded;
use Hypervel\Doctor\Diagnostics\DatabaseConnectionIsReachable;
use Hypervel\Doctor\Diagnostics\DebugModeMatchesEnvironment;
use Hypervel\Doctor\Diagnostics\DisabledModulesAreInstalled;
use Hypervel\Doctor\Diagnostics\EnvironmentFileExists;
use Hypervel\Doctor\Diagnostics\EnvironmentFileIsGitIgnored;
use Hypervel\Doctor\Diagnostics\FilesystemDisksAreReachable;
use Hypervel\Doctor\Diagnostics\MigrationsAreUpToDate;
use Hypervel\Doctor\Diagnostics\ModulesAreInSync;
use Hypervel\Doctor\Diagnostics\OpcacheIsEnabledForCli;
use Hypervel\Doctor\Diagnostics\PhpAssertionsAreDisabled;
use Hypervel\Doctor\Diagnostics\PhpVersionSatisfiesComposerRequirement;
use Hypervel\Doctor\Diagnostics\PublicStorageLinkExists;
use Hypervel\Doctor\Diagnostics\QueueConnectionIsAsynchronous;
use Hypervel\Doctor\Diagnostics\QueueConnectionIsReachable;
use Hypervel\Doctor\Diagnostics\RecommendedPhpExtensionsAreLoaded;
use Hypervel\Doctor\Diagnostics\RedisConnectionsAreReachable;
use Hypervel\Doctor\Diagnostics\RedisSupportsConfiguredFeatures;
use Hypervel\Doctor\Diagnostics\RequiredConfigurationValuesAreSet;
use Hypervel\Doctor\Diagnostics\RequiredPhpExtensionsAreLoaded;
use Hypervel\Doctor\Diagnostics\ScheduledTasksRequireScheduler;
use Hypervel\Doctor\Diagnostics\SessionDriverIsReachable;
use Hypervel\Doctor\Diagnostics\SqliteDatabaseExists;
use Hypervel\Doctor\Diagnostics\StorageIsWritable;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Doctor\Support\PhpRuntime;
use Hypervel\Foundation\Application;
use Hypervel\Routing\Router;
use Hypervel\Support\ServiceProvider;

class DoctorServiceProvider extends ServiceProvider
{
    /**
     * Register the package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/doctor.php', 'doctor');

        $this->app->singleton(EnvironmentMode::class, static fn (Application $app): EnvironmentMode => EnvironmentMode::forEnvironment(
            $app->environment(),
            $app->make(Repository::class)->array('doctor.environments'),
        ));

        // Building these services runs application code or reads settings, so their
        // diagnostics receive a resolver and stay cheap and safe to build on every run.
        $this->app->bind(ApplicationTrustedHostIsConfigured::class, static fn (Application $app): ApplicationTrustedHostIsConfigured => new ApplicationTrustedHostIsConfigured(
            $app->make(Configured::class),
            $app->make(Router::class),
            static fn (): HttpKernel => $app->make(HttpKernel::class),
            $app->make(EnvironmentMode::class),
        ));
        $this->app->bind(MigrationsAreUpToDate::class, static fn (Application $app): MigrationsAreUpToDate => new MigrationsAreUpToDate(
            $app,
            $app->make(ConsoleKernel::class),
            static fn (): Migrator => $app->make(Migrator::class),
        ));
        $this->app->bind(ScheduledTasksRequireScheduler::class, static fn (Application $app): ScheduledTasksRequireScheduler => new ScheduledTasksRequireScheduler(
            static fn (): Schedule => $app->make(Schedule::class),
        ));

        // INI settings can change while a worker runs, so each diagnostic reads the process afresh.
        $this->app->bind(PhpRuntime::class, static fn (): PhpRuntime => PhpRuntime::current());

        $this->app->singleton(Doctor::class, static function (Application $app): Doctor {
            $doctor = new Doctor($app, $app->make(Repository::class), $app->make(EnvironmentMode::class));

            return $doctor->diagnostics([
                EnvironmentFileExists::class,
                ApplicationKeyIsSet::class,
                PhpVersionSatisfiesComposerRequirement::class,
                RequiredPhpExtensionsAreLoaded::class,
                RecommendedPhpExtensionsAreLoaded::class,
                OpcacheIsEnabledForCli::class,
                PhpAssertionsAreDisabled::class,
                ApplicationTimezoneIsValid::class,
                ComposerAutoloadIsValid::class,
                ComposerAutoloadIsAuthoritative::class,
                ComposerLockIsFresh::class,
                ModulesAreInSync::class,
                DisabledModulesAreInstalled::class,
                ConfigurationFilesCanBeLoaded::class,
                ConfigurationCanBeCached::class,
                RequiredConfigurationValuesAreSet::class,
                BootstrapCacheMatchesEnvironment::class,
                DatabaseConnectionIsReachable::class,
                SqliteDatabaseExists::class,
                MigrationsAreUpToDate::class,
                CacheStoreIsReachable::class,
                RedisConnectionsAreReachable::class,
                RedisSupportsConfiguredFeatures::class,
                QueueConnectionIsReachable::class,
                QueueConnectionIsAsynchronous::class,
                SessionDriverIsReachable::class,
                ScheduledTasksRequireScheduler::class,
                PublicStorageLinkExists::class,
                FilesystemDisksAreReachable::class,
                StorageIsWritable::class,
                DebugModeMatchesEnvironment::class,
                EnvironmentFileIsGitIgnored::class,
                ApplicationTrustedHostIsConfigured::class,
                ComposerAuditPasses::class,
            ]);
        });
    }

    /**
     * Bootstrap the package services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                DiagnosticMakeCommand::class,
                DoctorCommand::class,
            ]);

            $this->publishes([
                __DIR__ . '/../config/doctor.php' => $this->app->configPath('doctor.php'),
            ], 'doctor-config');
        }
    }
}
