<?php

declare(strict_types=1);

namespace Hypervel\PHPStan;

use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Configuration\ApplicationEntry;
use Hypervel\Foundation\Configuration\ConfigMutationTracker;
use Hypervel\Foundation\Providers\ModulesServiceProvider;
use Hypervel\PHPStan\Support\RuntimeInputs;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\PackageRuntime;
use RuntimeException;

use function class_exists;

/** @internal */
final class ApplicationResolver
{
    public static function resolve(): Application
    {
        $entry = ApplicationEntry::discover();

        if ($entry->package) {
            if (! class_exists(PackageRuntime::class)) {
                throw new RuntimeException('Install hypervel/testing as a dev dependency to analyze a package.');
            }

            $runtimePath = $entry->root . '/.cache/hypervel/analysis';
            PackageRuntime::prepare($runtimePath);
            $app = $entry->create($runtimePath, refreshPackages: true);
        } else {
            $app = $entry->create();
        }

        self::boot($app, $entry);

        return $app;
    }

    public static function boot(Application $app, ApplicationEntry $entry): void
    {
        $environmentFile = $app->environmentFilePath();
        $app->instance(ConfigMutationTracker::class, new ConfigMutationTracker);
        $app->make(Kernel::class)->bootstrap();
        $app->make(ConfigMutationTracker::class)->stopObserving();

        // Analysis checks every installed module whether or not it is enabled in this
        // environment, so disabled modules still register their resources for lookup.
        if (($modulesProvider = $app->getProvider(ModulesServiceProvider::class)) instanceof ModulesServiceProvider) {
            $modules = $app->make(ModuleRegistry::class);

            foreach ($modules->all() as $module) {
                if (! $modules->isEnabled($module->name)) {
                    $modulesProvider->registerResources($module);
                }
            }
        }

        RuntimeInputs::captureBoot($app, $environmentFile, $entry);
    }
}
