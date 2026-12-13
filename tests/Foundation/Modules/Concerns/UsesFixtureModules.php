<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Modules\Concerns;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;

/**
 * Installs the fixture modules into a Testbench application before it boots.
 */
trait UsesFixtureModules
{
    /**
     * Resolve the application instance.
     */
    protected function resolveApplication(): ApplicationContract
    {
        $app = parent::resolveApplication();

        $app->singleton(ModuleRegistry::class, fn () => ModuleFixtures::registry(
            disabled: $app->make('config')->array('modules.disabled')
        ));

        return $app;
    }
}
